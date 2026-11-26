<?php

namespace App\Tests\GiftCard;

use App\Entity\GiftCard;
use App\Entity\GiftCardOperation;
use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus as PaymentStatus;
use App\Enum\GiftCardRefundResult as Result;
use App\Enum\GiftCardStatus as CardStatus;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\GiftCardRefundService;
use App\Service\GiftCard\Stripe\RefundClient;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Stripe\Exception\ApiConnectionException;

final class GiftCardRefundTest extends TestCase
{
    public function testUsedCardIsNeverRefunded(): void
    {
        $payment = $this->payment(CardStatus::USED);
        $stripe = $this->createMock(RefundClient::class);
        $stripe->expects(self::never())->method('createRefund');
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);

        self::assertSame(Result::USED, $service->request($payment->getGiftCard(), 'admin@example.test'));
        self::assertSame(PaymentStatus::CONFIRMED, $payment->getGiftCardPaymentStatus());
        self::assertSame('Remboursement refusé : carte utilisée', $operations[0]->getAction());
        self::assertSame('admin@example.test', $operations[0]->getActor());
    }

    public function testLostResponseKeepsCardBlockedAndRetriesSameRefund(): void
    {
        $payment = $this->payment();
        $stripe = $this->createMock(RefundClient::class);
        $attempts = [];
        $stripe->expects(self::exactly(2))->method('createRefund')->willReturnCallback(function (string $intent, int $amount, string $attempt) use ($payment, &$attempts): array {
            self::assertSame(CardStatus::REFUNDING, $payment->getGiftCard()->getStatus());
            self::assertSame('pi_testRefund', $intent);
            self::assertSame(8550, $amount);
            $attempts[] = $attempt;
            if (count($attempts) === 1) {
                throw new ApiConnectionException('Timeout');
            }

            return $this->refund($payment, 'succeeded');
        });
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);
        $card = $payment->getGiftCard();
        self::assertSame(Result::PENDING, $service->request($card, 'admin@example.test'));
        self::assertSame(CardStatus::REFUNDING, $card->getEffectiveStatus());
        self::assertSame(Result::CONFIRMED, $service->request($card, 'admin@example.test'));
        self::assertSame($attempts[0], $attempts[1]);
        self::assertSame(Result::ALREADY_REFUNDED, $service->request($card, 'admin@example.test'));
        self::assertSame(CardStatus::REFUNDED, $card->getEffectiveStatus());
        self::assertSame(PaymentStatus::REFUNDED, $payment->getGiftCardPaymentStatus());
        self::assertSame('re_testRefund', $payment->getStripeRefundId());
        self::assertSame(['Remboursement demandé', 'Réponse Stripe indisponible : carte bloquée', 'Remboursement confirmé'], array_map(static fn (GiftCardOperation $op) => $op->getAction(), $operations));
    }

    public function testPendingRefundRefreshesByReferenceAndRestoresExpiredCardOnFailure(): void
    {
        $payment = $this->payment(CardStatus::EXPIRED);
        $stripe = $this->createMock(RefundClient::class);
        $stripe->expects(self::once())->method('createRefund')->willReturnCallback(fn () => $this->refund($payment, 'pending'));
        $stripe->expects(self::once())->method('retrieveRefund')->with('re_testRefund')->willReturnCallback(fn () => $this->refund($payment, 'failed'));
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);
        $card = $payment->getGiftCard();

        self::assertSame(Result::PENDING, $service->request($card, 'admin@example.test'));
        self::assertSame(Result::FAILED, $service->request($card, 'admin@example.test'));
        self::assertSame(CardStatus::EXPIRED, $card->getStatus());
        self::assertSame(PaymentStatus::CONFIRMED, $payment->getGiftCardPaymentStatus());
    }

    public function testIncorrectStripeAmountLeavesCardBlocked(): void
    {
        $payment = $this->payment();
        $stripe = $this->createStub(RefundClient::class);
        $stripe->method('createRefund')->willReturnCallback(fn () => array_replace($this->refund($payment, 'succeeded'), ['amount' => 200]));
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);

        self::assertSame(Result::PENDING, $service->request($payment->getGiftCard(), 'admin@example.test'));
        self::assertSame(CardStatus::REFUNDING, $payment->getGiftCard()->getEffectiveStatus());
        self::assertNull($payment->getStripeRefundId());
    }

    public function testExternalConfirmedRefundRecordsConflictWithoutRewritingUsage(): void
    {
        $payment = $this->payment(CardStatus::USED);
        $refund = $this->refund($payment, 'succeeded');
        $stripe = $this->createMock(RefundClient::class);
        $stripe->expects(self::once())->method('retrieveRefund')->with('re_testRefund')->willReturn($refund);
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);

        $service->observe(['data' => ['object' => $refund]]);
        $service->observe(['data' => ['object' => $refund]]);

        self::assertSame(CardStatus::USED, $payment->getGiftCard()->getStatus());
        self::assertSame(PaymentStatus::REFUNDED, $payment->getGiftCardPaymentStatus());
        self::assertCount(1, $operations);
        self::assertSame('Conflit : remboursement Stripe après utilisation', $operations[0]->getAction());
    }

    public function testAnOldUncertainRefundIsSearchedWithoutCreatingAnotherRefund(): void
    {
        $payment = $this->payment(CardStatus::REFUNDING);
        $payment->startRefund(CardStatus::AVAILABLE);
        (new \ReflectionProperty($payment, 'refundStartedAt'))->setValue($payment, new \DateTimeImmutable('-1 day'));
        $stripe = $this->createMock(RefundClient::class);
        $stripe->expects(self::never())->method('createRefund');
        $stripe->expects(self::once())->method('findRefund')->with('pi_testRefund', $payment->getRefundAttemptKey())->willReturn(null);
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);

        self::assertSame(Result::PENDING, $service->request($payment->getGiftCard(), 'admin@example.test'));
        self::assertSame(CardStatus::REFUNDING, $payment->getGiftCard()->getStatus());
    }

    public function testExternalPartialRefundBlocksTheCardAndRequiresManualReview(): void
    {
        $payment = $this->payment();
        $refund = array_replace($this->refund($payment, 'succeeded'), ['amount' => 200]);
        $stripe = $this->createMock(RefundClient::class);
        $stripe->method('retrieveRefund')->willReturn($refund);
        $stripe->expects(self::never())->method('createRefund');
        $operations = [];
        $service = $this->service($payment, $stripe, $operations);

        $service->observe(['data' => ['object' => $refund]]);
        $service->observe(['data' => ['object' => $refund]]);

        self::assertNotNull($payment->getPartialRefundObservedAt());
        self::assertSame(CardStatus::REFUNDING, $payment->getGiftCard()->getStatus());
        self::assertSame(Result::UNAVAILABLE, $service->request($payment->getGiftCard(), 'admin@example.test'));
        self::assertCount(1, $operations);
    }

    private function payment(CardStatus $state = CardStatus::AVAILABLE): Payment
    {
        $payment = GiftCardCheckoutTest::purchase(true);
        $payment->setStatus(PaymentStatus::CONFIRMED->value);
        $payment->setStripePaymentIntentId('pi_testRefund');
        $card = new GiftCard();
        $card->setStatus($state);
        $payment->setGiftCard($card);

        return $payment;
    }

    private function refund(Payment $payment, string $status): array
    {
        return [
            'id' => 're_testRefund',
            'payment_intent' => 'pi_testRefund',
            'amount' => 8550,
            'status' => $status,
            'currency' => 'eur',
            'metadata' => ['gift_card_refund' => $payment->getRefundAttemptKey()],
        ];
    }

    private function service(Payment $payment, RefundClient $stripe, array &$operations): GiftCardRefundService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::atLeastOnce())->method('refresh')->with($payment->getGiftCard(), LockMode::PESSIMISTIC_WRITE);
        $em->method('persist')->willReturnCallback(static function (GiftCardOperation $operation) use (&$operations): void {
            $operations[] = $operation;
        });
        $payments = $this->createStub(PaymentRepository::class);
        $payments->method('findOneBy')->willReturn($payment);
        $payments->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, callable $fn) => $fn($payment));

        return new GiftCardRefundService($em, $payments, $stripe);
    }
}
