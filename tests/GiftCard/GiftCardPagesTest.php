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

    public function testLegalDocumentsAreReadableAndDownloadableInTestMode(): void
    {
        $client = self::createClient();

        foreach ([
            'cgv',
            'mentions-legales',
            'confidentialite',
        ] as $document) {
            $client->request('GET', '/cartes-cadeaux/'.$document);

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main', 'NON PUBLIABLE');
            self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');

            $client->request('GET', '/cartes-cadeaux/'.$document.'?telecharger=1');

            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame(
                'Content-Disposition',
                'attachment; filename="'.$document.'.txt"',
            );
            self::assertSame(
                file_get_contents(dirname(__DIR__, 2).'/docs/cartes-cadeaux/'.$document.'-projet.txt'),
                $client->getResponse()->getContent(),
            );
        }
    }

    public function testAllPublishedLegalDocumentsAreRequiredForLiveSales(): void
    {
        $directory = sys_get_temp_dir().'/gift-card-legal-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($directory, 0700));

        $variables = [
            'GIFT_CARD_LIVE_LEGAL_DIR' => $directory,
            'GIFT_CARD_LIVE_TERMS_FILE' => $directory.'/cgv-publiees.txt',
        ];

        $previous = [];

        foreach ($variables as $name => $value) {
            $previous[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        $documents = [
            'cgv' => 'cgv-publiees.txt',
            'mentions-legales' => 'mentions-legales-publiees.txt',
            'confidentialite' => 'confidentialite-publiee.txt',
        ];

        try {
            foreach ($documents as $filename) {
                file_put_contents($directory.'/'.$filename, 'Document fictif de test.');
            }

            $client = self::createClient();
            $client->disableReboot();

            self::getContainer()->set(
                StripeConfiguration::class,
                GiftCardCheckoutTest::configuration(StripeMode::LIVE, '1'),
            );

            $payments = $this->createMock(PaymentRepository::class);
            $payments->expects(self::never())->method('reserveGiftCardPurchase');
            self::getContainer()->set(PaymentRepository::class, $payments);

            foreach ($documents as $document => $filename) {
                $path = $directory.'/'.$filename;

                foreach ([null, '', "DOCUMENT NON PUBLIABLE EN L'ÉTAT"] as $invalid) {
                    if ($invalid === null) {
                        unlink($path);
                    } else {
                        file_put_contents($path, $invalid);
                    }

                    $client->request('GET', '/cartes-cadeaux/'.$document);
                    self::assertResponseStatusCodeSame(503);

                    $client->request('GET', '/cartes-cadeaux/'.$document.'?telecharger=1');
                    self::assertResponseStatusCodeSame(503);

                    $client->request('GET', '/cartes-cadeaux');
                    self::assertResponseIsSuccessful();
                    self::assertSelectorNotExists('main form');

                    $client->request('POST', '/cartes-cadeaux', [
                        'gift_card' => ['amount' => '50.00'],
                    ]);

                    self::assertResponseStatusCodeSame(503);

                    file_put_contents($path, 'Document fictif de test.');
                }
            }

            $client->request('GET', '/cartes-cadeaux');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('main form');

            self::ensureKernelShutdown();

            $client = self::createClient();
            $client->disableReboot();

            self::getContainer()->set(
                StripeConfiguration::class,
                GiftCardCheckoutTest::configuration(StripeMode::LIVE),
            );

            $payments = $this->createMock(PaymentRepository::class);
            $payments->expects(self::never())->method('reserveGiftCardPurchase');
            self::getContainer()->set(PaymentRepository::class, $payments);

            $client->request('POST', '/cartes-cadeaux', [
                'gift_card' => ['amount' => '50.00'],
            ]);
            self::assertResponseStatusCodeSame(503);

            foreach ($documents as $document => $filename) {
                $client->request('GET', '/cartes-cadeaux/'.$document);
                self::assertResponseIsSuccessful();
                self::assertSelectorTextContains('main', 'Document fictif de test.');
            }
        } finally {
            self::ensureKernelShutdown();

            foreach ($previous as $name => [$env, $server]) {
                if ($env === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $env;
                }

                if ($server === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $server;
                }
            }

            foreach ($documents as $filename) {
                if (is_file($directory.'/'.$filename)) {
                    unlink($directory.'/'.$filename);
                }
            }

            rmdir($directory);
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

    public function testContractExportPreservesOriginalTermsAndPdf(): void
    {
        $payment = GiftCardCheckoutTest::purchase();
        $payment->setAmount('85.50');
        $payment->setStripePaymentIntentId('pi_fixture');

        $terms = 'Conditions historiques acceptées.';
        $details = $payment->getGiftCardDetails();
        $details['termsText'] = $terms;
        $details['termsVersion'] = hash('sha256', $terms);
        (new \ReflectionProperty($payment, 'giftCardDetails'))->setValue($payment, $details);

        $card = new \App\Entity\GiftCard();
        (new \ReflectionProperty($card, 'id'))->setValue($card, 123);
        $payment->setGiftCard($card);

        $pdf = "%PDF-1.4\nPDF fictif de test.";
        $delivery = new \App\Entity\GiftCardDelivery($card);
        $delivery->recordPdf($pdf);

        $payments = $this->createMock(PaymentRepository::class);
        $payments->expects(self::exactly(2))->method('findOneBy')->with([
            'id' => 42,
            'stripeMode' => StripeMode::TEST,
        ])->willReturn($payment);

        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->expects(self::once())->method('find')->with(
            \App\Entity\GiftCardDelivery::class,
            ['card' => 123],
        )->willReturn($delivery);

        $controller = new \App\Controller\Admin\GiftCardAdminController(
            GiftCardCheckoutTest::configuration(),
            $payments,
        );

        $response = $controller->contractDocument(42, 'contrat', $em);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('85,50 EUR', $response->getContent());
        self::assertStringEndsWith($terms, $response->getContent());

        $response = $controller->contractDocument(42, 'carte', $em);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame($pdf, $response->getContent());
    }

    public function testContractExportRejectsAnotherStripeMode(): void
    {
        $payments = $this->createStub(PaymentRepository::class);
        $payments->method('findOneBy')->willReturn(null);

        $controller = new \App\Controller\Admin\GiftCardAdminController(
            GiftCardCheckoutTest::configuration(StripeMode::LIVE),
            $payments,
        );

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $controller->contractDocument(
            42,
            'contrat',
            $this->createStub(\Doctrine\ORM\EntityManagerInterface::class),
        );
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
            ['GET', '/admin/cartes-cadeaux/achats/123/documents/contrat'],
            ['GET', '/admin/cartes-cadeaux/achats/123/documents/carte'],
            ['POST', '/admin/cartes-cadeaux/123/relancer-envoi'],
            ['POST', '/admin/cartes-cadeaux/123/rembourser'],
            ['POST', '/admin/cartes-cadeaux/123/utiliser'],
        ] as [$method, $path]) {
            $client->request($method, $path);
            self::assertResponseRedirects('/');
        }
    }
}
