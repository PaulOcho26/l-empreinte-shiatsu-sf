<?php

namespace App\Tests\GiftCard;

use App\Service\GiftCard\Stripe\StripeConfiguration;
use App\Enum\StripeMode;
use App\Entity\GiftCard;
use App\Entity\GiftCardDelivery;
use App\Entity\Payment;
use App\Enum\GiftCardPaymentStatus as Status;
use App\Message\DeliverGiftCard;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\GiftCardDeliveryService;
use App\Service\GiftCard\GiftCardPdf;
use App\Service\GiftCard\GiftCardService;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\GiftCardCheckout;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class GiftCardCheckoutTest extends TestCase
{
    public const KEY = '0123456789abcdef0123456789abcdef';
    public const SESSION = 'cs_test_sample';
    public const URL = 'https://checkout.stripe.com/c/pay/'.self::SESSION;

    public function testCheckoutCreationRetriesWithTheSameStripeKeyAndReusesTheStoredSession(): void
    {
        $payment = self::purchase();
        $stripe = $this->createMock(CheckoutClient::class);
        $attempt = 0;
        $stripe->expects(self::exactly(2))->method('create')->willReturnCallback(function (array $parameters, string $key) use (&$attempt, $payment): array {
            self::assertNotNull($payment->getCheckoutStartedAt());
            self::assertSame('gift-card-checkout-test-'.self::KEY, $key);
            self::assertSame('42', $parameters['client_reference_id']);
            self::assertSame(8550, $parameters['line_items'][0]['price_data']['unit_amount']);
            self::assertSame('eur', $parameters['line_items'][0]['price_data']['currency']);
            self::assertSame(['card'], $parameters['allowed_payment_method_types']);
            self::assertSame('http://localhost:8000/cartes-cadeaux/'.self::KEY.'/retour', $parameters['success_url']);
            if (++$attempt === 1) {
                throw new \RuntimeException('Réponse perdue');
            }

            return self::session('open', 'unpaid');
        });
        $stripe->expects(self::once())->method('retrieve')->with(self::SESSION)->willReturn(self::session('open', 'unpaid'));
        $service = $this->checkout($payment, $stripe, $this->neverPersist());

        try {
            $service->start(self::KEY);
            self::fail('La première requête doit simuler une réponse perdue.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Réponse perdue', $exception->getMessage());
        }

        self::assertSame(self::URL, $service->start(self::KEY));
        self::assertSame(self::URL, $service->start(self::KEY));
        self::assertSame(self::SESSION, $payment->getStripeCheckoutSessionId());
        self::assertNull($payment->getGiftCard());
    }

    public function testAnOldAttemptCannotStartAnotherStripeSession(): void
    {
        $payment = self::purchase();
        $payment->markCheckoutStarted(new \DateTimeImmutable('-25 hours'));
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::never())->method('create');

        $this->expectException(\DomainException::class);
        $this->checkout($payment, $stripe, $this->neverPersist())->start(self::KEY);
    }

    public function testRepeatedConfirmedWebhookIssuesOneCardAndNeverRegresses(): void
    {
        $payment = self::purchase(true);
        $session = self::session('complete', 'paid');
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::exactly(3))->method('verifyEvent')->willReturn(
            self::event('checkout.session.completed', $session),
            self::event('checkout.session.async_payment_succeeded', $session),
            self::event('checkout.session.expired', self::session('expired', 'unpaid')),
        );
        $stripe->expects(self::once())->method('retrieve')->with(self::SESSION)->willReturn($session);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $delivery = null;
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function ($entity) use (&$delivery): void {
            if ($entity instanceof GiftCard) {
                (new \ReflectionProperty($entity, 'id'))->setValue($entity, 123);
            } else {
                self::assertInstanceOf(GiftCardDelivery::class, $entity);
                $delivery = $entity;
            }
        });
        $entityManager->method('find')->willReturnCallback(static function (string $class, array $id) use (&$delivery): ?GiftCardDelivery {
            self::assertSame(GiftCardDelivery::class, $class);
            self::assertSame(['card' => 123], $id);

            return $delivery;
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (DeliverGiftCard $message): Envelope {
            self::assertSame(self::KEY, $message->purchaseKey);

            return new Envelope($message);
        });
        $checkout = $this->checkout($payment, $stripe, $entityManager, $bus);

        $checkout->receive('payload', 'signature');
        $code = $payment->getGiftCard()?->getCode();
        $checkout->receive('payload', 'signature');
        $checkout->receive('payload', 'signature');

        self::assertSame(Status::CONFIRMED, $payment->getGiftCardPaymentStatus());
        self::assertSame('pi_sample', $payment->getStripePaymentIntentId());
        self::assertSame('Éléonore', $payment->getGiftCard()->getRecipientName());
        self::assertMatchesRegularExpression('/^[0-9A-F]{32}$/', $code);
        self::assertSame($code, $payment->getGiftCard()->getCode());
    }

    public function testLiveWebhookIsRejectedBeforeRetrievingStripeData(): void
    {
        $payment = self::purchase(true);
        $event = self::event('checkout.session.completed', self::session('complete', 'paid'));
        $event['livemode'] = true;
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->method('verifyEvent')->willReturn($event);
        $stripe->expects(self::never())->method('retrieve');

        $this->expectException(\InvalidArgumentException::class);
        $this->checkout($payment, $stripe, $this->neverPersist())->receive('payload', 'signature');
    }

    #[DataProvider('unpaidEvents')]
    public function testUnpaidWebhookCannotIssueACard(string $type, string $sessionStatus, Status $expected): void
    {
        $payment = self::purchase(true);
        $session = self::session($sessionStatus, 'unpaid');
        $stripe = $this->createStub(CheckoutClient::class);
        $stripe->method('verifyEvent')->willReturn(self::event($type, $session));
        $stripe->method('retrieve')->willReturn($session);

        $this->checkout($payment, $stripe, $this->neverPersist())->receive('payload', 'signature');

        self::assertSame($expected, $payment->getGiftCardPaymentStatus());
        self::assertNull($payment->getGiftCard());
    }

    public static function unpaidEvents(): iterable
    {
        yield ['checkout.session.completed', 'complete', Status::PENDING];
        yield ['checkout.session.async_payment_failed', 'complete', Status::FAILED];
        yield ['checkout.session.expired', 'expired', Status::EXPIRED];
    }

    #[DataProvider('incorrectSessionFields')]
    public function testWebhookRejectsMismatchedServerData(array $overrides): void
    {
        $payment = self::purchase(true);
        $session = self::session('complete', 'paid');
        $stripe = $this->createStub(CheckoutClient::class);
        $stripe->method('verifyEvent')->willReturn(self::event('checkout.session.completed', $session));
        $stripe->method('retrieve')->willReturn(array_replace_recursive($session, $overrides));

        $this->expectException(\InvalidArgumentException::class);
        $this->checkout($payment, $stripe, $this->neverPersist())->receive('payload', 'signature');
    }

    public static function incorrectSessionFields(): iterable
    {
        yield 'live session' => [['livemode' => true]];
        yield 'wrong session' => [['id' => 'cs_test_other']];
        yield 'wrong currency' => [['currency' => 'usd']];
        yield 'wrong amount' => [['amount_total' => 8551]];
        yield 'wrong reference' => [['client_reference_id' => '43']];
        yield 'wrong metadata' => [['metadata' => ['gift_card_purchase' => str_repeat('0', 32)]]];
        yield 'intent not succeeded' => [['payment_intent' => ['status' => 'processing']]];
        yield 'live intent' => [['payment_intent' => ['livemode' => true]]];
        yield 'wrong amount received' => [['payment_intent' => ['amount_received' => 500]]];
        yield 'wrong intent metadata' => [['payment_intent' => ['metadata' => ['gift_card_purchase' => str_repeat('0', 32)]]]];
    }

    public function testCancellationRequiresAnExpiredSessionFromStripe(): void
    {
        $payment = self::purchase(true);
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::once())->method('retrieve')->with(self::SESSION)->willReturn(self::session('open', 'unpaid'));
        $stripe->expects(self::once())->method('expire')->with(self::SESSION)->willReturn(self::session('expired', 'unpaid'));

        $this->checkout($payment, $stripe, $this->neverPersist())->cancel(self::KEY);

        self::assertSame(Status::CANCELLED, $payment->getGiftCardPaymentStatus());
        self::assertNull($payment->getGiftCard());
    }

    public function testClosedLiveSalesRejectANewAttemptButAllowAnExistingAttemptToResume(): void
    {
        $payment = self::purchase(mode: StripeMode::LIVE);
        $stripe = $this->createMock(CheckoutClient::class);
        $session = self::session('open', 'unpaid', StripeMode::LIVE);
        $stripe->expects(self::once())->method('create')
            ->with(self::callback(static function (array $parameters): bool {
                self::assertSame(['card'], $parameters['allowed_payment_method_types']);
                self::assertArrayNotHasKey('payment_method_types', $parameters);
                self::assertSame(['enabled' => false], $parameters['adaptive_pricing']);
                self::assertSame('https://cartes.example.test/cartes-cadeaux/'.self::KEY.'/retour', $parameters['success_url']);

                return true;
            }), 'gift-card-checkout-live-'.self::KEY)->willReturn($session);
        $service = $this->checkout($payment, $stripe, $this->neverPersist(), configuration: self::configuration(StripeMode::LIVE));

        try {
            $service->start(self::KEY);
            self::fail('Les nouveaux achats réels doivent être désactivés.');
        } catch (\DomainException) {
            self::assertNull($payment->getCheckoutStartedAt());
        }

        $payment->markCheckoutStarted(new \DateTimeImmutable());
        self::assertSame($session['url'], $service->start(self::KEY));
        self::assertSame($session['id'], $payment->getStripeCheckoutSessionId());
    }

    public function testOpeningLiveSalesWithoutAWebhookSecretCannotStartAnAttempt(): void
    {
        $payment = self::purchase(mode: StripeMode::LIVE);
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::never())->method('create');
        $configuration = new StripeConfiguration('live', 'rk_live_fixture', '', 'https://cartes.example.test', '1');

        try {
            $this->checkout($payment, $stripe, $this->neverPersist(), configuration: $configuration)->start(self::KEY);
            self::fail('Le secret de signature est requis avant de démarrer un achat réel.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('secret du webhook', $exception->getMessage());
        }

        self::assertNull($payment->getCheckoutStartedAt());
    }

    public function testLiveSessionCanBeCancelledAfterSalesClose(): void
    {
        $payment = self::purchase(true, StripeMode::LIVE);
        $open = self::session('open', 'unpaid', StripeMode::LIVE);
        $expired = self::session('expired', 'unpaid', StripeMode::LIVE);
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::once())->method('retrieve')->with($open['id'])->willReturn($open);
        $stripe->expects(self::once())->method('expire')->with($open['id'])->willReturn($expired);

        $this->checkout($payment, $stripe, $this->neverPersist(), configuration: self::configuration(StripeMode::LIVE))
            ->cancel(self::KEY);

        self::assertSame(Status::CANCELLED, $payment->getGiftCardPaymentStatus());
    }

    public function testCheckoutAndCancellationCannotReachAnExistingPurchaseOfTheOtherMode(): void
    {
        $payment = self::purchase(true, StripeMode::LIVE);
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->expects(self::never())->method('create');
        $stripe->expects(self::never())->method('retrieve');
        $stripe->expects(self::never())->method('expire');
        $stripe->method('verifyEvent')->willReturn(self::event('checkout.session.completed', self::session('complete', 'paid')));
        $service = $this->checkout($payment, $stripe, $this->neverPersist());

        self::assertNull($service->start(self::KEY));
        $service->cancel(self::KEY);
        $service->receive('payload', 'signature');
        self::assertSame(Status::PENDING, $payment->getGiftCardPaymentStatus());
    }

    public function testLiveWebhookConfirmsExistingPurchaseWithSalesClosed(): void
    {
        $payment = self::purchase(true, StripeMode::LIVE);
        $session = self::session('complete', 'paid', StripeMode::LIVE);
        $stripe = $this->createMock(CheckoutClient::class);
        $stripe->method('verifyEvent')->willReturn(self::event('checkout.session.completed', $session));
        $stripe->expects(self::once())->method('retrieve')->with($session['id'])->willReturn($session);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))->method('persist');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static fn (DeliverGiftCard $message) => new Envelope($message));

        $this->checkout($payment, $stripe, $em, $bus, self::configuration(StripeMode::LIVE))->receive('payload', 'signature');

        self::assertSame(Status::CONFIRMED, $payment->getGiftCardPaymentStatus());
        self::assertNotNull($payment->getGiftCard());
    }

    public function testLivePaymentIntentOfTheWrongModeCannotIssueACard(): void
    {
        $payment = self::purchase(true, StripeMode::LIVE);
        $session = self::session('complete', 'paid', StripeMode::LIVE);
        $stripe = $this->createStub(CheckoutClient::class);
        $stripe->method('verifyEvent')->willReturn(self::event('checkout.session.completed', $session));
        $session['payment_intent']['livemode'] = false;
        $stripe->method('retrieve')->willReturn($session);

        $this->expectException(\InvalidArgumentException::class);
        $this->checkout($payment, $stripe, $this->neverPersist(), configuration: self::configuration(StripeMode::LIVE))
            ->receive('payload', 'signature');
    }

    public static function purchase(bool $withSession = false, StripeMode $mode = StripeMode::TEST): Payment
    {
        $payment = (new Payment())->setAmount('85.50')->setStatus(Status::PENDING->value);
        foreach ([
            'id' => 42,
            'stripeMode' => $mode,
            'giftCardRequestKey' => self::KEY,
            'expectedAmountCents' => 8550,
            'giftCardDetails' => [
                'purchaserName' => 'Camille',
                'purchaserEmail' => 'camille@example.test',
                'recipientName' => 'Éléonore',
                'message' => null,
            ],
        ] as $field => $value) {
            (new \ReflectionProperty(Payment::class, $field))->setValue($payment, $value);
        }
        if ($withSession) {
            $payment->markCheckoutStarted(new \DateTimeImmutable());
            $payment->setStripeCheckoutSessionId(str_replace('cs_test_', 'cs_'.$mode->value.'_', self::SESSION));
        }

        return $payment;
    }

    public static function session(string $status, string $paymentStatus, StripeMode $mode = StripeMode::TEST): array
    {
        return [
            'id' => str_replace('cs_test_', 'cs_'.$mode->value.'_', self::SESSION),
            'url' => str_replace('cs_test_', 'cs_'.$mode->value.'_', self::URL),
            'livemode' => $mode->isLive(),
            'currency' => 'eur',
            'mode' => 'payment',
            'amount_total' => 8550,
            'client_reference_id' => '42',
            'metadata' => ['gift_card_purchase' => self::KEY],
            'status' => $status,
            'payment_status' => $paymentStatus,
            'payment_intent' => [
                'id' => 'pi_sample',
                'status' => 'succeeded',
                'livemode' => $mode->isLive(),
                'currency' => 'eur',
                'amount_received' => 8550,
                'metadata' => ['gift_card_purchase' => self::KEY],
            ],
        ];
    }

    private static function event(string $type, array $session): array
    {
        return ['livemode' => $session['livemode'], 'type' => $type, 'data' => ['object' => $session]];
    }

    private function checkout(Payment $payment, CheckoutClient $stripe, EntityManagerInterface $entityManager, ?MessageBusInterface $bus = null, ?StripeConfiguration $configuration = null): GiftCardCheckout
    {
        $repository = $this->createStub(PaymentRepository::class);
        $repository->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, StripeMode $mode, callable $fn) => $payment->getStripeMode() === $mode ? $fn($payment) : null);
        $configuration ??= self::configuration();
        $giftCards = new GiftCardService($entityManager, $this->createStub(ValidatorInterface::class), $repository, 50, 100000, $configuration);

        if ($bus === null) {
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::never())->method('dispatch');
        }
        $delivery = new GiftCardDeliveryService(
            $entityManager,
            $repository,
            $bus,
            new GiftCardPdf(dirname(__DIR__, 2)),
            $this->createStub(TransportInterface::class),
            'smtp://localhost',
            'cartes-cadeaux@tests.example.test',
            $configuration,
        );

        return new GiftCardCheckout($repository, $stripe, $giftCards, $delivery, $configuration);
    }

    public static function configuration(StripeMode $mode = StripeMode::TEST, string $liveEnabled = '0'): StripeConfiguration
    {
        $base = $mode->isLive() ? 'https://cartes.example.test' : 'http://localhost:8000';

        return new StripeConfiguration($mode->value, 'rk_'.$mode->value.'_fixture', 'whsec_fixture', $base, $liveEnabled);
    }

    private function neverPersist(): EntityManagerInterface&MockObject
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        return $entityManager;
    }
}
