<?php

namespace App\Tests\GiftCard;

use App\Message\DeliverGiftCard;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\RefundClient;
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

        $form = $crawler->selectButton('Payer avec Stripe en mode test')->form([
            'gift_card[amount]' => '0,00',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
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
        $payments->method('withLockedGiftCardPurchase')->willReturnCallback(static fn (string $key, callable $fn) => $fn($payment));
        $payments->method('findOneBy')->willReturn($payment);
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $container->set(CheckoutClient::class, $stripe);

        $crawler = $client->request('GET', '/cartes-cadeaux');
        $form = $crawler->selectButton('Payer avec Stripe en mode test')->form([
            'gift_card[amount]' => '85,50',
            'gift_card[purchaserName]' => 'Camille',
            'gift_card[purchaserEmail]' => 'camille@example.com',
            'gift_card[recipientName]' => 'Éléonore',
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
