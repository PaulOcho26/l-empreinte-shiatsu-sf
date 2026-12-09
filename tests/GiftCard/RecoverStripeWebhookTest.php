<?php

namespace App\Tests\GiftCard;

use App\Command\RecoverStripeWebhooksCommand;
use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use App\Service\GiftCard\Stripe\StripeCheckoutClient;
use App\Service\GiftCard\Stripe\StripeWebhookInbox;
use App\Service\GiftCard\Stripe\StripeWebhookIngress;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RecoverStripeWebhookTest extends TestCase
{
    public function testRecoveryChecksModeAndUsesTheTransactionalInboxWithoutFinancialWrites(): void
    {
        $stripeConfiguration = GiftCardCheckoutTest::configuration();
        $stripe = new StripeCheckoutClient($stripeConfiguration);
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('executeStatement')->willReturn(1);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (ProcessStripeWebhook $message): Envelope {
            self::assertSame(StripeMode::TEST, $message->mode);
            self::assertSame('evt_recovery', $message->eventId);

            return new Envelope($message);
        });
        $ingress = new StripeWebhookIngress($stripe, $stripeConfiguration, new StripeWebhookInbox($db, $bus));
        $http = $this->createMock(ClientInterface::class);
        $until = time() - 10;
        $http->expects(self::once())->method('request')->willReturnCallback(static function (
            string $method, string $url, array $headers, array $parameters
        ) use ($until): array {
            self::assertSame('get', $method);
            self::assertSame('https://api.stripe.com/v1/events', $url);
            self::assertContains('refund.created', $parameters['types']);
            self::assertSame(['gte' => $until - 3600, 'lt' => $until], $parameters['created']);
            $event = [
                'id' => 'evt_recovery', 'object' => 'event', 'type' => 'refund.created', 'livemode' => false,
                'data' => ['object' => ['id' => 're_test', 'payment_intent' => 'pi_test']],
            ];

            return [json_encode([
                'object' => 'list', 'url' => '/v1/events', 'has_more' => false,
                'data' => [array_replace($event, ['id' => 'evt_crossed', 'livemode' => true]), $event],
            ], JSON_THROW_ON_ERROR), 200, []];
        });
        $previous = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);
        try {
            $tester = new CommandTester(new RecoverStripeWebhooksCommand($stripe, $ingress));
            self::assertSame(Command::FAILURE, $tester->execute(['--hours' => '1', '--until' => (string) $until]));
            self::assertStringContainsString('2 événement(s) examiné(s), 1 enregistré(s), 1 rejeté(s)', $tester->getDisplay());
        } finally {
            ApiRequestor::setHttpClient($previous);
        }
    }
}
