<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Entity\GiftCard;
use App\Entity\GiftCardOperation;
use App\Enum\GiftCardStatus;
use App\Enum\GiftCardConsumptionResult;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use App\Service\GiftCard\Stripe\RefundClient;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

final class GiftCardServiceTest extends TestCase
{
    private const TERMS = 'Conditions générales de vente de test.';

    private const REQUEST_KEY = '0123456789abcdef0123456789abcdef';

    #[DataProvider('validAmounts')]
    public function testRegistersGuestPurchaseWithoutIssuingCard(string $amount, int $cents, string $decimal): void
    {
        $draft = $this->newCard($amount);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::once())->method('reserveGiftCardPurchase')->with(
            self::REQUEST_KEY,
            $cents,
            $decimal,
            null,
            [
                'purchaserName' => 'Sandrine',
                'purchaserEmail' => 'acheteur@example.com',
                'recipientName' => 'Éléonore & Louis',
                'message' => 'Un moment pour vous deux.',
                'termsText' => self::TERMS,
                'termsVersion' => hash('sha256', self::TERMS),
            ],
            StripeMode::TEST,
            true,
        )->willReturn(true);

        $this->service($entityManager, $payments)->registerPendingPurchase($draft, self::REQUEST_KEY, self::TERMS);

        self::assertNull($draft->getId());
        self::assertNull($draft->getCode());
        self::assertNull($draft->getExpiresAt());
    }

    public static function validAmounts(): iterable
    {
        yield ['0,50', 50, '0.50'];
        yield ['85,5', 8550, '85.50'];
        yield ['1000', 100000, '1000.00'];
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidAmountBeforePersistence(string $amount): void
    {
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::never())->method('reserveGiftCardPurchase');
        $this->expectException(ValidationFailedException::class);

        $this->service($this->createStub(EntityManagerInterface::class), $payments)
            ->registerPendingPurchase($this->newCard($amount), self::REQUEST_KEY, self::TERMS);
    }

    #[DataProvider('outOfBoundsAmounts')]
    public function testRejectsAmountsOutsideConfiguredBounds(string $amount): void
    {
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::never())->method('reserveGiftCardPurchase');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('entre 0,50 € et 1000,00 €');

        $this->service($this->createStub(EntityManagerInterface::class), $payments)
            ->registerPendingPurchase($this->newCard($amount), self::REQUEST_KEY, self::TERMS);
    }

    public static function outOfBoundsAmounts(): iterable
    {
        yield ['0.49'];
        yield ['1000.01'];
    }

    public static function invalidAmounts(): iterable
    {
        yield ['0'];
        yield ['0,00'];
        yield ['-2'];
        yield ['1,001'];
        yield ['1e3'];
        yield ['100000000'];
    }

    #[DataProvider('statuses')]
    public function testConsumptionChecksCurrentStatusUnderLock(
        GiftCardStatus $initial,
        bool $pastExpiry,
        GiftCardConsumptionResult $result,
        GiftCardStatus $final,
    ): void {
        $card = $this->newCard('1.00');
        $card->setStatus($initial);
        $card->setRemainingAmountCents($initial === GiftCardStatus::USED ? 0 : 100);
        $card->setExpiresAt(new \DateTimeImmutable($pastExpiry ? 'yesterday' : 'tomorrow'));

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())
            ->method('findOneBy')
            ->with(['card' => $card, 'requestKey' => self::REQUEST_KEY])
            ->willReturn(null);

        $entityManager = $this->consumptionEntityManager($card, $operations);
        $entityManager->expects(
            $result === GiftCardConsumptionResult::SETTLED ? self::once() : self::never()
        )->method('persist');

        $service = $this->service($entityManager, $this->createStub(PaymentRepository::class));

        self::assertSame(
            $result,
            $service->consume($card, 100, 100, self::REQUEST_KEY),
        );
        self::assertSame($final, $card->getStatus());
    }

    public static function statuses(): iterable
    {
        yield 'available' => [
            GiftCardStatus::AVAILABLE,
            false,
            GiftCardConsumptionResult::SETTLED,
            GiftCardStatus::USED,
        ];
        yield 'used' => [
            GiftCardStatus::USED,
            false,
            GiftCardConsumptionResult::UNAVAILABLE,
            GiftCardStatus::USED,
        ];
        yield 'refunding' => [
            GiftCardStatus::REFUNDING,
            false,
            GiftCardConsumptionResult::UNAVAILABLE,
            GiftCardStatus::REFUNDING,
        ];
        yield 'refunded' => [
            GiftCardStatus::REFUNDED,
            false,
            GiftCardConsumptionResult::UNAVAILABLE,
            GiftCardStatus::REFUNDED,
        ];
        yield 'expired by date' => [
            GiftCardStatus::AVAILABLE,
            true,
            GiftCardConsumptionResult::UNAVAILABLE,
            GiftCardStatus::EXPIRED,
        ];
        yield 'already expired' => [
            GiftCardStatus::EXPIRED,
            true,
            GiftCardConsumptionResult::UNAVAILABLE,
            GiftCardStatus::EXPIRED,
        ];
    }

    public function testPartialDebitKeepsCardAvailableAndRecordsExactCents(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(8550);

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())
            ->method('findOneBy')
            ->willReturn(null);

        $entityManager = $this->consumptionEntityManager($card, $operations);
        $recordedOperation = null;
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (object $operation) use (&$recordedOperation): bool {
                if (!$operation instanceof GiftCardOperation) {
                    return false;
                }
                $recordedOperation = $operation;

                return true;
            }));

        $result = $this->service(
            $entityManager,
            $this->createStub(PaymentRepository::class),
        )->consume($card, 2500, 8550, self::REQUEST_KEY);

        self::assertSame(GiftCardConsumptionResult::DEBITED, $result);
        self::assertSame(6050, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
        self::assertInstanceOf(GiftCardOperation::class, $recordedOperation);
        self::assertEquals(2500, $recordedOperation->getAmountCents());
        self::assertEquals(6050, $recordedOperation->getBalanceAfterCents());
        self::assertSame(self::REQUEST_KEY, $recordedOperation->getRequestKey());
    }

    public function testSecondDebitSettlesCardWhenBalanceReachesZero(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(8550);

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::exactly(2))
            ->method('findOneBy')
            ->willReturn(null);

        $entityManager = $this->consumptionEntityManager($card, $operations, 2);
        $recordedOperations = [];
        $entityManager->expects(self::exactly(2))
            ->method('persist')
            ->with(self::isInstanceOf(GiftCardOperation::class))
            ->willReturnCallback(static function (GiftCardOperation $operation) use (&$recordedOperations): void {
                $recordedOperations[] = $operation;
            });

        $service = $this->service(
            $entityManager,
            $this->createStub(PaymentRepository::class),
        );

        $first = $service->consume($card, 2550, 8550, self::REQUEST_KEY);
        self::assertSame(GiftCardConsumptionResult::DEBITED, $first);
        self::assertSame(6000, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());

        $secondKey = 'abcdef0123456789abcdef0123456789';
        $second = $service->consume($card, 6000, 6000, $secondKey);

        self::assertSame(GiftCardConsumptionResult::SETTLED, $second);
        self::assertSame(0, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::USED, $card->getStatus());
        self::assertCount(2, $recordedOperations);
        self::assertEquals(2550, $recordedOperations[0]->getAmountCents());
        self::assertEquals(6000, $recordedOperations[0]->getBalanceAfterCents());
        self::assertEquals(6000, $recordedOperations[1]->getAmountCents());
        self::assertEquals(0, $recordedOperations[1]->getBalanceAfterCents());
    }

    public function testReplayingSameRequestKeyDoesNotDebitTwice(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(6050);

        $existingOperation = new GiftCardOperation(
            $card,
            'Utilisation partielle',
            null,
            null,
            2500,
            6050,
            self::REQUEST_KEY,
        );

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())
            ->method('findOneBy')
            ->willReturn($existingOperation);

        $entityManager = $this->consumptionEntityManager($card, $operations);
        $entityManager->expects(self::never())->method('persist');

        $result = $this->service(
            $entityManager,
            $this->createStub(PaymentRepository::class),
        )->consume($card, 2500, 8550, self::REQUEST_KEY);

        self::assertSame(GiftCardConsumptionResult::ALREADY_RECORDED, $result);
        self::assertSame(6050, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
    }

    public function testStaleFormCannotDebitCard(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(6050);

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())->method('findOneBy')->willReturn(null);

        $entityManager = $this->consumptionEntityManager($card, $operations);
        $entityManager->expects(self::never())->method('persist');

        $result = $this->service(
            $entityManager,
            $this->createStub(PaymentRepository::class),
        )->consume($card, 1000, 8550, self::REQUEST_KEY);

        self::assertSame(GiftCardConsumptionResult::STALE_FORM, $result);
        self::assertSame(6050, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
    }

    public function testInsufficientBalanceCannotDebitCard(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(1000);

        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())->method('findOneBy')->willReturn(null);

        $entityManager = $this->consumptionEntityManager($card, $operations);
        $entityManager->expects(self::never())->method('persist');

        $result = $this->service(
            $entityManager,
            $this->createStub(PaymentRepository::class),
        )->consume($card, 1500, 1000, self::REQUEST_KEY);

        self::assertSame(GiftCardConsumptionResult::INSUFFICIENT_BALANCE, $result);
        self::assertSame(1000, $card->getRemainingAmountCents());
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
    }

    public function testCannotUseACardFromTheOtherMode(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $payment = GiftCardCheckoutTest::purchase(true, StripeMode::LIVE);
        $payment->setGiftCard($card);
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::once())->method('findOneBy')->with(['giftCard' => $card])->willReturn($payment);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $transaction) => $transaction());
        $em->expects(self::never())->method('persist');

        self::assertSame(
            GiftCardConsumptionResult::UNAVAILABLE,
            $this->service($em, $payments)->consume($card, 8550, 8550, self::REQUEST_KEY),
        );
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
    }

    public function testUseChecksRemotePartialRefundBeforeMarkingCardUsed(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $card->setRemainingAmountCents(8550);
        $purchase = GiftCardCheckoutTest::purchase(true);
        $purchase->setStatus('CONFIRMED')->setStripePaymentIntentId('pi_sample');
        $purchase->setGiftCard($card);
        $payments = $this->createMock(PaymentRepository::class);
        $payments->method('findOneBy')->willReturn($purchase);
        $payments->expects(self::once())->method('withLockedGiftCardPurchase')->willReturnCallback(
            static fn (string $key, StripeMode $mode, callable $operation) => $operation($purchase),
        );
        $operations = $this->createMock(EntityRepository::class);
        $operations->expects(self::once())->method('findOneBy')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('refresh')->with($card, LockMode::PESSIMISTIC_WRITE);
        $em->expects(self::once())
            ->method('getRepository')
            ->with(GiftCardOperation::class)
            ->willReturn($operations);
        $refunds = $this->createMock(RefundClient::class);
        $refunds->expects(self::once())->method('listRefunds')->with('pi_sample')->willReturn([
            GiftCardCheckoutTest::refund('re_first', 1000, 'pending'),
        ]);

        self::assertSame(
            GiftCardConsumptionResult::UNAVAILABLE,
            $this->service($em, $payments, $refunds)->consume($card, 100, 8550, self::REQUEST_KEY),
        );
        self::assertSame(GiftCardStatus::REFUNDING, $card->getStatus());
    }

    #[DataProvider('validityDates')]
    public function testCalendarMonthValidity(string $issued, string $expected): void
    {
        $service = $this->service(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(PaymentRepository::class),
        );

        self::assertSame(
            $expected,
            $service->calculateExpirationDate(new \DateTimeImmutable($issued))->format('Y-m-d'),
        );
    }

    public static function validityDates(): iterable
    {
        yield 'normal' => ['2026-12-10', '2027-06-10'];
        yield 'leap year' => ['2027-08-31', '2028-02-29'];
        yield 'ordinary year' => ['2028-08-31', '2029-02-28'];
    }

    public function testExistingCardKeepsItsExpirationDate(): void
    {
        $card = $this->newCard('85.50');
        $expiry = new \DateTimeImmutable('2027-12-10');
        $card->setExpiresAt($expiry);

        $payment = GiftCardCheckoutTest::purchase(true);
        $payment->setStatus('CONFIRMED')->setStripePaymentIntentId('pi_sample');
        $payment->setGiftCard($card);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        $this->service($em, $this->createStub(PaymentRepository::class))
            ->issueForConfirmedPayment($payment);

        self::assertSame($card, $payment->getGiftCard());
        self::assertSame($expiry, $card->getExpiresAt());
    }

    private function consumptionEntityManager(
        GiftCard $card,
        EntityRepository $operations,
        int $calls = 1,
    ): EntityManagerInterface {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly($calls))
            ->method('refresh')
            ->with($card, LockMode::PESSIMISTIC_WRITE);
        $entityManager->expects(self::exactly($calls))
            ->method('getRepository')
            ->with(GiftCardOperation::class)
            ->willReturn($operations);
        $entityManager->expects(self::exactly($calls))
            ->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $transaction) => $transaction());

        return $entityManager;
    }

    private function newCard(string $amount): GiftCard
    {
        $card = (new GiftCard())->setAmount($amount)->setRecipientName('Éléonore & Louis');
        $card->setPurchaserName('Sandrine');
        $card->setPurchaserEmail('acheteur@example.com');
        $card->setMessage('Un moment pour vous deux.');

        return $card;
    }

    private function service(EntityManagerInterface $entityManager, PaymentRepository $payments, ?RefundClient $refundClient = null): GiftCardService
    {
        return new GiftCardService(
            $entityManager,
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $payments,
            50,
            100_000,
            GiftCardCheckoutTest::configuration(),
            new GiftCardRefundService($entityManager, $payments, $refundClient ?? $this->createStub(RefundClient::class), GiftCardCheckoutTest::configuration()),
        );
    }
}
