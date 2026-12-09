<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use App\Repository\PaymentRepository;
use App\Service\GiftCard\Stripe\CheckoutClient;
use App\Service\GiftCard\Stripe\RefundClient;
use App\Service\GiftCard\Stripe\StripeWebhookHandler;
use Doctrine\DBAL\Connection;
use Stripe\Exception\ApiConnectionException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class StripeWebhookHandlerTest extends KernelTestCase
{
    public function testBothStripeDoctrineTransportsUsePolling(): void
    {
        self::bootKernel();
        foreach (['stripe_webhooks', 'stripe_webhooks_failed'] as $name) {
            $transport = self::getContainer()->get('messenger.transport.'.$name);
            $connection = (new \ReflectionProperty($transport, 'connection'))->getValue($transport);
            self::assertSame(\Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection::class, $connection::class);
        }
    }

    public function testHandlerPassesOnlySanitizedFailureToMessengerAndTracksTheRetry(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('fetchAssociative')->willReturn([
            'event_type' => 'refund.updated',
            'projection' => '{"id":"re_fixture","payment_intent":"pi_fixture"}',
        ]);
        $db->expects(self::once())->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters): int {
            self::assertSame('stripe_api', $parameters['error']);
            self::assertSame('pending', $parameters['status']);
            self::assertSame(2, $parameters['generation']);
            self::assertSame('test', $parameters['mode']);

            return 1;
        });
        $container->set('doctrine.dbal.default_connection', $db);
        $container->set(PaymentRepository::class, $this->createStub(PaymentRepository::class));
        $stripe = $this->createMockForIntersectionOfInterfaces([CheckoutClient::class, RefundClient::class]);
        $stripe->expects(self::once())->method('retrievePaymentIntent')
            ->willThrowException(new ApiConnectionException('fixture private error detail'));
        $container->set(CheckoutClient::class, $stripe);

        $handler = $container->get(StripeWebhookHandler::class);
        $message = new ProcessStripeWebhook(StripeMode::TEST, 'evt_fixture', 2);
        try {
            $handler($message);
            self::fail('Le worker doit pouvoir replanifier le message.');
        } catch (\RuntimeException $exception) {
            self::assertSame('stripe_api', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            $failed = new WorkerMessageFailedEvent(new Envelope($message), 'stripe_webhooks', $exception);
            $failed->setForRetry();
            $handler->onFailure($failed);
        }
    }
}
