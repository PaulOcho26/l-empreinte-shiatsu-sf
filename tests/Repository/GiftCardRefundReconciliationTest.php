<?php

namespace App\Tests\Repository;

use App\Entity\Payment;
use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use App\Service\GiftCard\Stripe\RefundClient;
use App\Service\GiftCard\Stripe\StripeWebhookHandler;
use App\Service\GiftCard\Stripe\StripeWebhookIngress;
use App\Tests\GiftCard\GiftCardCheckoutTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Stripe\Exception\ApiConnectionException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GiftCardRefundReconciliationTest extends KernelTestCase
{
    private PaymentRepository $payments;
    private EntityManagerInterface $em;
    private Connection $db;
    private string $key;
    private string $intent;
    private string $sessionId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->payments = self::getContainer()->get(PaymentRepository::class);
        $this->key = bin2hex(random_bytes(16));
        $this->intent = 'pi_'.$this->key;
        $this->sessionId = 'cs_test_'.$this->key;
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        parent::tearDown();
    }

    public function testEarlyRefundAndLaterCheckoutReplayPersistOneDeliveryAfterRefundFailure(): void
    {
        $this->db->beginTransaction();
        $session = $this->reserve();
        $pending = GiftCardCheckoutTest::refund('re_'.$this->key, 1000, 'pending', $this->intent);
        $failed = array_replace($pending, ['status' => 'failed']);
        $stripe = $this->stripe($session);
        $stripe->expects(self::once())->method('findSessionForPaymentIntent')->with($this->intent)->willReturn($this->sessionId);
        $stripe->expects(self::once())->method('retrievePaymentIntent')->with($this->intent)->willReturn($session['payment_intent']);
        $stripe->method('verifyEvent')->willReturn(
            $this->event('refund.created', $pending),
            $this->event('checkout.session.completed', $session),
            $this->event('refund.failed', $failed),
            $this->event('checkout.session.completed', $session),
        );
        $stripe->method('listRefunds')->willReturn([], [$pending], [$failed], [$failed]);
        $stripe->method('retrieveRefund')->willReturn($pending, $failed);
        $checkout = self::getContainer()->get(GiftCardCheckout::class);

        $checkout->processEvent($stripe->verifyEvent('early refund', 'ignored by fixture'));
        $checkout->processEvent($stripe->verifyEvent('late checkout', 'ignored by fixture'));
        self::assertSame('REFUND_HOLD', $this->paymentRow()['status']);
        self::assertNull($this->paymentRow()['gift_card_id']);
        self::assertSame(0, $this->queuedDeliveries());
        $this->em->clear();

        $checkout->processEvent($stripe->verifyEvent('refund failed', 'ignored by fixture'));
        $first = $this->paymentRow();
        self::assertSame('CONFIRMED', $first['status']);
        self::assertNotNull($first['gift_card_id']);
        self::assertSame(1, $this->queuedDeliveries());
        $this->em->clear();

        $checkout->processEvent($stripe->verifyEvent('checkout replay', 'ignored by fixture'));
        self::assertSame($first['gift_card_id'], $this->paymentRow()['gift_card_id']);
        self::assertSame(1, $this->queuedDeliveries());
    }

    public function testInterruptedReadRollsBackPaymentIntentAndDelivery(): void
    {
        $this->db->beginTransaction();
        $session = $this->reserve();
        $stripe = $this->stripe($session);
        $stripe->method('verifyEvent')->willReturn($this->event('checkout.session.completed', $session));
        $stripe->method('listRefunds')->willThrowException(new ApiConnectionException('interrupted'));
        $checkout = self::getContainer()->get(GiftCardCheckout::class);

        try {
            $checkout->processEvent($stripe->verifyEvent('checkout', 'ignored by fixture'));
            self::fail('L’interruption doit remonter au webhook.');
        } catch (ApiConnectionException) {
            $row = $this->paymentRow();
            self::assertSame('PENDING', $row['status']);
            self::assertNull($row['stripe_payment_intent_id']);
            self::assertNull($row['gift_card_id']);
            self::assertSame(0, $this->queuedDeliveries());
        }
    }

    public function testWebhookRollsBackPaymentCardAndDeliveryBeforeCommitThenResumesWithoutDuplicates(): void
    {
        $this->db->beginTransaction();
        $session = $this->reserve();
        $stripe = $this->stripe($session);
        $stripe->expects(self::exactly(2))->method('listRefunds')->with($this->intent)->willReturn([]);
        $eventId = 'evt_'.$this->key;
        $event = $this->event('checkout.session.completed', $session) + ['id' => $eventId];
        $container = self::getContainer();
        self::assertTrue($container->get(StripeWebhookIngress::class)->recordAuthenticated($event));
        $handler = $container->get(StripeWebhookHandler::class);
        $message = new ProcessStripeWebhook(StripeMode::TEST, $eventId, 0);
        $rolledBackCardId = null;

        try {
            $this->db->transactional(function () use ($handler, $message, $eventId, &$rolledBackCardId): void {
                $handler($message);
                $row = $this->paymentRow();
                self::assertSame('CONFIRMED', $row['status']);
                self::assertSame($this->intent, $row['stripe_payment_intent_id']);
                $rolledBackCardId = $row['gift_card_id'];
                self::assertNotNull($rolledBackCardId);
                self::assertSame(1, $this->cardRows('gift_card', 'id', $rolledBackCardId));
                self::assertSame(1, $this->cardRows('gift_card_delivery', 'card_id', $rolledBackCardId));
                self::assertSame(1, $this->queuedDeliveries());
                self::assertSame('processed', $this->inboxStatus($eventId));

                throw new \RuntimeException('interruption before commit');
            });
            self::fail('L’interruption doit provoquer un rollback.');
        } catch (\RuntimeException $exception) {
            self::assertSame('interruption before commit', $exception->getMessage());
        }

        $row = $this->paymentRow();
        self::assertSame('PENDING', $row['status']);
        self::assertNull($row['stripe_checkout_session_id']);
        self::assertNull($row['stripe_payment_intent_id']);
        self::assertNull($row['gift_card_id']);
        self::assertSame('pending', $this->inboxStatus($eventId));
        self::assertSame(0, $this->cardRows('gift_card', 'id', $rolledBackCardId));
        self::assertSame(0, $this->cardRows('gift_card_delivery', 'card_id', $rolledBackCardId));
        self::assertSame(0, $this->queuedDeliveries());

        $this->em->clear();
        $handler($message);
        $cardId = $this->paymentRow()['gift_card_id'];
        self::assertNotNull($cardId);
        $this->em->clear();
        $handler($message);

        self::assertSame('CONFIRMED', $this->paymentRow()['status']);
        self::assertSame($cardId, $this->paymentRow()['gift_card_id']);
        self::assertSame('processed', $this->inboxStatus($eventId));
        self::assertSame(1, $this->cardRows('gift_card', 'id', $cardId));
        self::assertSame(1, $this->cardRows('gift_card_delivery', 'card_id', $cardId));
        self::assertSame(1, $this->queuedDeliveries());
    }

    private function inboxStatus(string $eventId): string
    {
        return $this->db->fetchOne("SELECT status FROM stripe_webhook_event WHERE mode = 'test' AND event_id = ?", [$eventId]);
    }

    private function cardRows(string $table, string $column, int $id): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM $table WHERE $column = ?", [$id]);
    }

    public function testConcurrentWriterCannotAcquireThePurchaseLock(): void
    {
        $this->reserve();
        $concurrent = DriverManager::getConnection($this->db->getParams());
        try {
            $this->payments->withLockedGiftCardPurchase($this->key, StripeMode::TEST, function () use ($concurrent): void {
                try {
                    $concurrent->fetchOne('SELECT id FROM payment WHERE gift_card_request_key = ? FOR UPDATE NOWAIT', [$this->key]);
                    self::fail('Le deuxième écrivain ne doit pas obtenir le verrou.');
                } catch (DriverException $exception) {
                    self::assertSame('55P03', $exception->getSQLState());
                }
            });
            self::assertNotFalse($concurrent->fetchOne('SELECT id FROM payment WHERE gift_card_request_key = ? FOR UPDATE NOWAIT', [$this->key]));
        } finally {
            $concurrent->close();
            $this->db->executeStatement('DELETE FROM payment WHERE gift_card_request_key = ?', [$this->key]);
        }
    }

    private function reserve(): array
    {
        self::assertTrue($this->payments->reserveGiftCardPurchase($this->key, 8550, '85.50', null, [
            'purchaserName' => 'Acheteur',
            'purchaserEmail' => 'buyer@example.test',
            'recipientName' => 'Bénéficiaire',
            'message' => null,
        ], StripeMode::TEST, true));
        $id = $this->payments->withLockedGiftCardPurchase($this->key, StripeMode::TEST, static function (Payment $payment): int {
            $payment->markCheckoutStarted(new \DateTimeImmutable());

            return $payment->getId();
        });
        $session = GiftCardCheckoutTest::session('complete', 'paid');
        $session['id'] = $this->sessionId;
        $session['client_reference_id'] = (string) $id;
        $session['metadata']['gift_card_purchase'] = $this->key;
        $session['payment_intent']['id'] = $this->intent;
        $session['payment_intent']['metadata']['gift_card_purchase'] = $this->key;

        return $session;
    }

    private function stripe(array $session): CheckoutClient&RefundClient&MockObject
    {
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::atLeastOnce())->method('retrieve')->with($this->sessionId)->willReturn($session);
        self::getContainer()->set(CheckoutClient::class, $stripe);

        return $stripe;
    }

    private function event(string $type, array $object): array
    {
        return ['livemode' => false, 'type' => $type, 'data' => ['object' => $object]];
    }

    private function paymentRow(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM payment WHERE gift_card_request_key = ?', [$this->key]);
    }

    private function queuedDeliveries(): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'gift_cards' AND body LIKE ?", ['%'.$this->key.'%']);
    }
}
