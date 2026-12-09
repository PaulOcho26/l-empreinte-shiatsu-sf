<?php

namespace App\Tests\GiftCard;

use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use App\Service\GiftCard\Stripe\StripeNetworkBudget;
use App\Service\GiftCard\Stripe\StripeWebhookInbox;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class StripeWebhookInboxTest extends TestCase
{
    public function testDuplicateAndIgnoredEventDoNotQueueMessages(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::exactly(2))->method('executeStatement')->willReturn(0, 1);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $inbox = new StripeWebhookInbox($db, $bus);

        self::assertFalse($inbox->store(StripeMode::TEST, 'evt_duplicate', 'refund.created', ['id' => 're_test']));
        self::assertTrue($inbox->store(StripeMode::TEST, 'evt_ignored', 'ignored.event', null));
    }

    public function testReplayQueuesTheReturnedGenerationExactlyOnce(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::exactly(2))->method('fetchOne')->willReturn('2', false);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (ProcessStripeWebhook $message): Envelope {
            self::assertSame(2, $message->generation);
            self::assertSame(StripeMode::TEST, $message->mode);
            self::assertSame('evt_replay', $message->eventId);

            return new Envelope($message);
        });
        $inbox = new StripeWebhookInbox($db, $bus);

        self::assertTrue($inbox->replay(StripeMode::TEST, 'evt_replay', '00000000-0000-0000-0000-000000000001'));
        self::assertFalse($inbox->replay(StripeMode::TEST, 'evt_replay', '00000000-0000-0000-0000-000000000001'));
    }

    public function testRedeliveryWithNoPendingGenerationIsIgnored(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('fetchAssociative')->willReturn(false);
        $db->expects(self::never())->method('executeStatement');

        $inbox = new StripeWebhookInbox($db, $this->createStub(MessageBusInterface::class));
        $inbox->process(new ProcessStripeWebhook(StripeMode::TEST, 'evt_stale', 0), static fn () => self::fail('Le traitement ne doit pas être rejoué.'));
    }

    public function testFailureDoesNotMarkTheEventProcessed(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('transactional')->willReturnCallback(static fn (callable $work) => $work($db));
        $db->expects(self::once())->method('fetchAssociative')->willReturn([
            'event_type' => 'refund.created',
            'projection' => '{"id":"re_test","payment_intent":"pi_test"}',
        ]);
        $db->expects(self::never())->method('executeStatement');
        $inbox = new StripeWebhookInbox($db, $this->createStub(MessageBusInterface::class));
        $this->expectException(\RuntimeException::class);

        $inbox->process(new ProcessStripeWebhook(StripeMode::TEST, 'evt_retry', 0), static function (array $event): void {
            self::assertFalse($event['livemode']);
            self::assertSame('pi_test', $event['data']['object']['payment_intent']);
            throw new \RuntimeException('interrupted');
        });
    }

    public function testNetworkBudgetIsRestoredAfterFailure(): void
    {
        $budget = new StripeNetworkBudget();
        $deadline = new \ReflectionProperty(StripeNetworkBudget::class, 'deadline');
        try {
            $budget->run(static function () use ($budget, $deadline): void {
                $deadline->setValue($budget, hrtime(true) - 1);
                $budget->timeout();
            });
            self::fail('Une opération hors délai doit échouer.');
        } catch (\Stripe\Exception\ApiConnectionException) {
            self::assertSame(8, $budget->timeout());
        }
    }
}
