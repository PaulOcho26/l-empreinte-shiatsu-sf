<?php

namespace App\Tests\GiftCard;

use App\Entity\User;
use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use App\Repository\PaymentRepository;
use App\Repository\UserRepository;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\RefundClient;
use Doctrine\DBAL\Connection;
use Stripe\Exception\ApiConnectionException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

final class StripeWebhookAdminTest extends WebTestCase
{
    private const PAGE = '/admin/cartes-cadeaux/evenements-stripe';

    public function testReplayRequiresAdministratorAndCsrfAndOnlyQueuesCurrentMode(): void
    {
        $client = $this->browser();
        $db = $this->createMock(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([[
            'event_id' => 'evt_fixture', 'event_type' => 'refund.updated', 'status' => 'failed',
            'received_at' => '2026-12-09 12:00:00+00', 'queued_at' => '2026-12-09 12:00:00+00',
            'last_error' => 'stripe_api', 'failure_count' => 6, 'generation' => 0, 'replayable' => true,
        ]]);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('fetchOne')->willReturnCallback(static function (string $sql, array $parameters): int {
            self::assertSame('test', $parameters['mode']);
            self::assertSame('evt_fixture', $parameters['id']);
            self::assertTrue(Uuid::isValid($parameters['actor']));

            return 1;
        });
        self::getContainer()->set('doctrine.dbal.default_connection', $db);
        $transport = new InMemoryTransport();
        self::getContainer()->set('messenger.transport.stripe_webhooks', $transport);

        $client->request('POST', self::PAGE.'/evt_fixture/relancer', ['_token' => 'invalid']);
        self::assertCount(0, $transport->getSent());

        $form = $client->request('GET', self::PAGE)->selectButton('Remettre en file')->form();
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects(self::PAGE, 303);
        self::assertCount(1, $transport->getSent());
        $queued = $transport->getSent()[0]->getMessage();
        self::assertInstanceOf(ProcessStripeWebhook::class, $queued);
        self::assertSame(StripeMode::TEST, $queued->mode);
        self::assertSame(1, $queued->generation);
    }

    public function testUnauthenticatedReplayCannotReachTheInbox(): void
    {
        $client = self::createClient();
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('transactional');
        self::getContainer()->set('doctrine.dbal.default_connection', $db);

        $client->request('POST', self::PAGE.'/evt_fixture/relancer');
        self::assertResponseRedirects();
    }

    public function testUnavailableStripeRedirectsAdminWithExplicitMessage(): void
    {
        $client = $this->browser();
        $payment = GiftCardCheckoutTest::purchase(true);
        $payments = $this->createStub(PaymentRepository::class);
        $payments->method('countGiftCardPurchases')->willReturn(1);
        $payments->method('listGiftCardPurchases')->willReturn([$payment]);
        $payments->method('findOneBy')->willReturn($payment);
        $payments->method('withLockedGiftCardPurchase')->willReturnCallback(
            static fn (string $key, StripeMode $mode, callable $work) => $work($payment),
        );
        self::getContainer()->set(PaymentRepository::class, $payments);
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::once())->method('retrieve')->willThrowException(new ApiConnectionException('fixture outage'));
        self::getContainer()->set(CheckoutClient::class, $stripe);

        $purchases = '/admin/cartes-cadeaux/achats';
        $form = $client->request('GET', $purchases)->selectButton('Rapprocher avec Stripe')->form();
        $client->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects($purchases, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Rapprochement Stripe indisponible.');
        self::assertNull($payment->getGiftCard());
    }

    private function browser(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = (new User())->setEmail('stripe-admin@example.test')->setPassword('fixture')->setRoles(['ROLE_ADMIN']);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, Uuid::v7());
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $users->method('findOneBy')->willReturn($user);
        self::getContainer()->set(UserRepository::class, $users);
        $client->loginUser($user);

        return $client;
    }
}
