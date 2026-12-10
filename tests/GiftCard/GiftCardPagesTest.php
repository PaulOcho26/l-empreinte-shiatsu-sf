<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Message\DeliverGiftCard;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\RefundClient;
use App\Service\GiftCard\Stripe\StripeConfiguration;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class GiftCardPagesTest extends WebTestCase
{
    public function testGuestCanOpenFormAndInvalidAmountIsRejected(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/cartes-cadeaux');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Offrir une carte cadeau');
        self::assertSelectorExists('input[name="gift_card[_token]"]');

        $form = $crawler->selectButton('Commander et payer avec Stripe en mode test')->form([
            'gift_card[amount]' => '0,00',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
            'gift_card[termsAccepted]' => '1',
        ]);
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Saisissez un montant positif');
        self::assertSelectorTextNotContains('main', 'jeton CSRF');
    }

    public function testGuestSubmissionAndReplayRegisterPendingPurchaseWithoutQueuingEmail(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.async', $transport);

        $payments = $this->createMock(PaymentRepository::class);
        $container->set(PaymentRepository::class, $payments);

        $payment = GiftCardCheckoutTest::purchase();
        $payments->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, StripeMode $mode, callable $fn) => $payment->getStripeMode() === $mode ? $fn($payment) : null);
        $payments->method('findOneBy')->willReturn($payment);
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $container->set(CheckoutClient::class, $stripe);

        $crawler = $client->request('GET', '/cartes-cadeaux');
        $form = $crawler->selectButton('Commander et payer avec Stripe en mode test')->form([
            'gift_card[amount]' => '85,50',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
            'gift_card[termsAccepted]' => '1',
        ]);

        $key = $form->getValues()['gift_card[requestKey]'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        (new \ReflectionProperty($payment, 'giftCardRequestKey'))->setValue($payment, $key);
        $session = GiftCardCheckoutTest::session('open', 'unpaid');
        $session['metadata']['gift_card_purchase'] = $key;
        $stripe->expects(self::once())->method('create')->willReturn($session);
        $stripe->expects(self::once())->method('retrieve')->willReturn($session);
        $payments->expects(self::exactly(3))->method('reserveGiftCardPurchase')
            ->willReturnCallback(static function (string $requestKey, int $cents, string $amount, $payer, array $details) use ($key): bool {
                self::assertSame($key, $requestKey);
                self::assertSame(8550, $cents);
                self::assertSame('85.50', $amount);
                self::assertNull($payer);
                self::assertSame('camille@example.com', $details['purchaserEmail']);
                self::assertNull($details['message']);
                self::assertNotEmpty($details['termsText']);
                self::assertSame(
                    hash('sha256', $details['termsText']),
                    $details['termsVersion'],
                );

                return $details['recipientName'] === 'Éléonore';
            });

        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(GiftCardCheckoutTest::URL, 303);

        $client->request('GET', '/cartes-cadeaux/'.$key.'/retour', ['paid' => '1', 'annulation' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'En attente de confirmation du paiement.');
        self::assertNull($payment->getGiftCard());

        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(GiftCardCheckoutTest::URL, 303);

        $client->submit($form, ['gift_card[recipientName]' => 'Maëlys'], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Ce formulaire a déjà servi');
        self::assertCount(0, $transport->getSent());
    }

    public function testRejectsMissingConsentAndObsoleteTerms(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::never())->method('reserveGiftCardPurchase');
        self::getContainer()->set(PaymentRepository::class, $payments);

        foreach ([false, true] as $obsolete) {
            $crawler = $client->request('GET', '/cartes-cadeaux');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('input[name="gift_card[termsAccepted]"][checked]');

            $form = $crawler->selectButton('Commander et payer avec Stripe en mode test')->form([
                'gift_card[amount]' => '85,50',
                'gift_card[purchaserName]' => 'Camille',
                'gift_card[purchaserEmail]' => 'camille@example.com',
                'gift_card[recipientName]' => 'Éléonore',
                'gift_card[termsAccepted]' => '1',
            ]);

            $data = $form->getPhpValues();

            if ($obsolete) {
                $data['gift_card']['termsVersion'] = str_repeat('0', 64);
            } else {
                unset($data['gift_card']['termsAccepted']);
            }

            $client->request('POST', '/cartes-cadeaux', $data, server: [
                'HTTP_ORIGIN' => 'http://localhost',
            ]);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains(
                'main',
                $obsolete
                    ? 'Les conditions de vente ont changé'
                    : 'Vous devez accepter les conditions générales de vente',
            );
        }
    }

    public function testLivePurchasesRequirePublishedTerms(): void
    {
        $variable = 'GIFT_CARD_LIVE_TERMS_FILE';
        $previousEnv = $_ENV[$variable] ?? null;
        $previousServer = $_SERVER[$variable] ?? null;

        $missing = sys_get_temp_dir().'/missing-cgv-'.bin2hex(random_bytes(16));
        $_ENV[$variable] = $_SERVER[$variable] = $missing;

        try {
            $client = self::createClient();
            $client->disableReboot();

            self::getContainer()->set(
                StripeConfiguration::class,
                GiftCardCheckoutTest::configuration(StripeMode::LIVE, '1'),
            );

            $payments = $this->createMock(PaymentRepository::class);
            $payments->expects(self::never())->method('reserveGiftCardPurchase');
            self::getContainer()->set(PaymentRepository::class, $payments);

            $client->request('GET', '/cartes-cadeaux');
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('main form');
            self::assertSelectorTextContains('main', 'temporairement indisponibles');

            $client->request('POST', '/cartes-cadeaux', [
                'gift_card' => ['amount' => '50.00'],
            ]);

            self::assertResponseStatusCodeSame(503);
            self::assertSelectorNotExists('main form');
        } finally {
            self::ensureKernelShutdown();

            if ($previousEnv === null) {
                unset($_ENV[$variable]);
            } else {
                $_ENV[$variable] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER[$variable]);
            } else {
                $_SERVER[$variable] = $previousServer;
            }
        }
    }

    public function testServerModeAndSalesFlagCannotBeOverriddenByTheRequest(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set(StripeConfiguration::class, GiftCardCheckoutTest::configuration(StripeMode::LIVE));
        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::never())->method('reserveGiftCardPurchase');
        $payments->expects(self::once())->method('findOneBy')->with([
            'giftCardRequestKey' => GiftCardCheckoutTest::KEY,
            'stripeMode' => StripeMode::LIVE,
        ])->willReturn(null);
        self::getContainer()->set(PaymentRepository::class, $payments);

        $client->request('GET', '/cartes-cadeaux?mode=test&enabled=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'temporairement indisponibles');
        self::assertSelectorNotExists('main form');

        $client->request('GET', '/cartes-cadeaux/'.GiftCardCheckoutTest::KEY.'/retour?mode=test');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWebhookRejectsAnUnauthenticatedPayload(): void
    {
        $client = self::createClient();
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::once())->method('verifyEvent')->with('{"event":1}', 'invalid')
            ->willThrowException(new \InvalidArgumentException());
        $stripe->expects(self::never())->method('retrieve');
        self::getContainer()->set(CheckoutClient::class, $stripe);

        $client->request('POST', '/webhooks/stripe/cartes-cadeaux', server: ['HTTP_STRIPE_SIGNATURE' => 'invalid'], content: '{"event":1}');

        self::assertResponseStatusCodeSame(400);
    }

    public function testWebhookAcknowledgesOnlyAfterRecordingAndQueueingTheProjection(): void
    {
        $client = self::createClient();
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $session = GiftCardCheckoutTest::session('complete', 'paid');
        $session['customer_email'] = 'fixture@example.test';
        $stripe->expects(self::once())->method('verifyEvent')->with('{}', 'fixture')->willReturn([
            'id' => 'evt_fixture', 'livemode' => false, 'type' => 'checkout.session.completed', 'data' => ['object' => $session],
        ]);
        $stripe->expects(self::never())->method('retrieve');
        $stripe->expects(self::never())->method('listRefunds');
        self::getContainer()->set(CheckoutClient::class, $stripe);

        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters): int {
            self::assertSame('evt_fixture', $parameters['id']);
            self::assertArrayNotHasKey('customer_email', $parameters['projection']);
            self::assertArrayNotHasKey('payment_intent', $parameters['projection']);

            return 1;
        });
        self::getContainer()->set('doctrine.dbal.default_connection', $db);
        $transport = new InMemoryTransport();
        self::getContainer()->set('messenger.transport.stripe_webhooks', $transport);

        $client->request('POST', '/webhooks/stripe/cartes-cadeaux', server: ['HTTP_STRIPE_SIGNATURE' => 'fixture'], content: '{}');

        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $transport->getSent());
        self::assertSame('evt_fixture', $transport->getSent()[0]->getMessage()->eventId);
    }

    public function testWebhookReturns503WhenInboxCannotCommit(): void
    {
        $client = self::createClient();
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::once())->method('verifyEvent')->willReturn(['id' => 'evt_fixture', 'livemode' => false, 'type' => 'ignored.event']);
        self::getContainer()->set(CheckoutClient::class, $stripe);
        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->expects(self::once())->method('transactional')->willThrowException(new \RuntimeException('commit failed'));
        self::getContainer()->set('doctrine.dbal.default_connection', $db);

        $client->request('POST', '/webhooks/stripe/cartes-cadeaux', server: ['HTTP_STRIPE_SIGNATURE' => 'fixture'], content: '{}');

        self::assertResponseStatusCodeSame(503);
    }

    public function testSignedEventOfTheWrongModeDoesNotReachTheDatabase(): void
    {
        $client = self::createClient();
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::once())->method('verifyEvent')->willReturn(['id' => 'evt_other', 'livemode' => true, 'type' => 'ignored.event']);
        self::getContainer()->set(CheckoutClient::class, $stripe);
        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->expects(self::never())->method('transactional');
        self::getContainer()->set('doctrine.dbal.default_connection', $db);

        $client->request('POST', '/webhooks/stripe/cartes-cadeaux', server: ['HTTP_STRIPE_SIGNATURE' => 'fixture'], content: '{}');

        self::assertResponseStatusCodeSame(400);
    }

    public function testDeliveryMessageIsRoutedToTheDedicatedMessengerQueue(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $transport = new InMemoryTransport();
        $container->set('messenger.transport.gift_cards', $transport);

        $message = new DeliverGiftCard(GiftCardCheckoutTest::KEY);
        $container->get(MessageBusInterface::class)->dispatch($message);

        self::assertCount(1, $transport->getSent());
        self::assertSame($message, $transport->getSent()[0]->getMessage());
    }

    public function testAdminListRequiresAuthentication(): void
    {
        $client = self::createClient();
        $client->request('GET', '/admin/cartes-cadeaux');

        self::assertResponseRedirects('/');
    }

    public function testAdministrativePurchaseAndMutationRoutesRequireAuthentication(): void
    {
        $client = self::createClient();
        foreach ([
            ['GET', '/admin/cartes-cadeaux/achats'],
            ['POST', '/admin/cartes-cadeaux/123/relancer-envoi'],
            ['POST', '/admin/cartes-cadeaux/123/rembourser'],
            ['POST', '/admin/cartes-cadeaux/123/utiliser'],
        ] as [$method, $path]) {
            $client->request($method, $path);
            self::assertResponseRedirects('/');
        }
    }
}
