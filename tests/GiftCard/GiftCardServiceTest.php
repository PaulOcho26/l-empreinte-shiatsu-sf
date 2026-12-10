<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Entity\GiftCard;
use App\Enum\GiftCardStatus;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use App\Service\GiftCard\Stripe\RefundClient;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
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
        GiftCardStatus $result,
        GiftCardStatus $final,
    ): void {
        $card = $this->newCard('1.00');
        $card->setStatus($initial);
        $card->setExpiresAt(new \DateTimeImmutable($pastExpiry ? 'yesterday' : 'tomorrow'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('refresh')->with($card, LockMode::PESSIMISTIC_WRITE);
        $entityManager->expects(self::once())->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $transaction) => $transaction());

        $service = $this->service($entityManager, $this->createStub(PaymentRepository::class));

        self::assertSame($result, $service->consume($card));
        self::assertSame($final, $card->getStatus());
    }

    public static function statuses(): iterable
    {
        yield 'available' => [GiftCardStatus::AVAILABLE, false, GiftCardStatus::AVAILABLE, GiftCardStatus::USED];
        yield 'used' => [GiftCardStatus::USED, false, GiftCardStatus::USED, GiftCardStatus::USED];
        yield 'refunding' => [GiftCardStatus::REFUNDING, false, GiftCardStatus::REFUNDING, GiftCardStatus::REFUNDING];
        yield 'refunded' => [GiftCardStatus::REFUNDED, false, GiftCardStatus::REFUNDED, GiftCardStatus::REFUNDED];
        yield 'expired by date' => [GiftCardStatus::AVAILABLE, true, GiftCardStatus::EXPIRED, GiftCardStatus::EXPIRED];
        yield 'already expired' => [GiftCardStatus::EXPIRED, true, GiftCardStatus::EXPIRED, GiftCardStatus::EXPIRED];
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

        self::assertNull($this->service($em, $payments)->consume($card));
        self::assertSame(GiftCardStatus::AVAILABLE, $card->getStatus());
    }

    public function testUseChecksRemotePartialRefundBeforeMarkingCardUsed(): void
    {
        $card = $this->newCard('85.50');
        $card->setStatus(GiftCardStatus::AVAILABLE);
        $purchase = GiftCardCheckoutTest::purchase(true);
        $purchase->setStatus('CONFIRMED')->setStripePaymentIntentId('pi_sample');
        $purchase->setGiftCard($card);
        $payments = $this->createMock(PaymentRepository::class);
        $payments->method('findOneBy')->willReturn($purchase);
        $payments->expects(self::once())->method('withLockedGiftCardPurchase')->willReturnCallback(
            static fn (string $key, StripeMode $mode, callable $operation) => $operation($purchase),
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('refresh')->with($card, LockMode::PESSIMISTIC_WRITE);
        $refunds = $this->createMock(RefundClient::class);
        $refunds->expects(self::once())->method('listRefunds')->with('pi_sample')->willReturn([
            GiftCardCheckoutTest::refund('re_first', 1000, 'pending'),
        ]);

        self::assertSame(GiftCardStatus::REFUNDING, $this->service($em, $payments, $refunds)->consume($card));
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
