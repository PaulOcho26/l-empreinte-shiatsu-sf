<?php

namespace App\Tests\Repository;

use App\Enum\StripeMode;
use App\Message\DeliverGiftCard;
use App\Message\ProcessStripeWebhook;
use App\Service\GiftCard\Stripe\StripeWebhookInbox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

final class StripeWebhookInboxPersistenceTest extends KernelTestCase
{
    private Connection $db;
    private MessageBusInterface $bus;
    private StripeWebhookInbox $inbox;
    private string $id;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->db = $container->get('doctrine.dbal.default_connection');
        $this->bus = $container->get('messenger.bus.default');
        $this->inbox = $container->get(StripeWebhookInbox::class);
        $this->id = 'evt_'.bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        parent::tearDown();
    }

    public function testInboxInsertAndDoctrineSendCommitOrRollBackTogether(): void
    {
        $this->db->beginTransaction();
        $before = $this->queueSize('stripe_webhooks');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(function (ProcessStripeWebhook $message): Envelope {
            $this->bus->dispatch($message);
            throw new \RuntimeException('sender interrupted after SQL insert');
        });

        try {
            (new StripeWebhookInbox($this->db, $bus))->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']);
            self::fail('Le producteur doit remonter l’échec.');
        } catch (\RuntimeException $exception) {
            self::assertSame('sender interrupted after SQL insert', $exception->getMessage());
        }

        self::assertFalse($this->row());
        self::assertSame($before, $this->queueSize('stripe_webhooks'));
        self::assertTrue($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        self::assertFalse($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        self::assertTrue($this->inbox->store(StripeMode::LIVE, $this->id, 'ignored.event', null));
        self::assertSame('pending', $this->row()['status']);
        self::assertSame($before + 1, $this->queueSize('stripe_webhooks'));
    }

    public function testRollbackBeforeAckAndAdministrativeReplayAfterFailure(): void
    {
        $this->db->beginTransaction();
        $before = $this->queueSize('gift_cards');
        self::assertTrue($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        $initial = new ProcessStripeWebhook(StripeMode::TEST, $this->id, 0);
        try {
            $this->inbox->process($initial, function (): void {
                $this->bus->dispatch(new DeliverGiftCard(str_repeat('a', 32)));
                throw new \RuntimeException('worker interrupted after scheduling');
            });
            self::fail('Le traitement doit échouer.');
        } catch (\RuntimeException $exception) {
            self::assertSame('worker interrupted after scheduling', $exception->getMessage());
        }
        self::assertSame('pending', $this->row()['status']);
        self::assertSame($before, $this->queueSize('gift_cards'));

        $this->inbox->recordFailure($initial, true, 'stripe_api');
        self::assertSame('pending', $this->row()['status']);
        $this->inbox->recordFailure($initial, false, 'stripe_api');
        self::assertSame('failed', $this->row()['status']);
        $actor = '00000000-0000-0000-0000-000000000001';
        self::assertTrue($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        self::assertFalse($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        $this->inbox->process($initial, static fn () => self::fail('Ancien message après rejeu.'));
        $this->inbox->recordFailure($initial, false, 'stripe_api');
        self::assertSame('pending', $this->row()['status']);

        $replay = new ProcessStripeWebhook(StripeMode::TEST, $this->id, 1);
        $this->inbox->process($replay, fn () => $this->bus->dispatch(new DeliverGiftCard(str_repeat('a', 32))));
        $this->inbox->process($replay, static fn () => self::fail('Message redélivré après validation.'));
        self::assertSame('processed', $this->row()['status']);
        self::assertNull($this->row()['projection']);
        self::assertSame($actor, $this->row()['replayed_by']);
        self::assertSame($before + 1, $this->queueSize('gift_cards'));
    }

    public function testConcurrentWorkerCannotAcquireTheEventLock(): void
    {
        $this->db->executeStatement(
            "INSERT INTO stripe_webhook_event (mode, event_id, event_type, projection, status) VALUES ('test', ?, 'refund.created', '{}', 'pending')",
            [$this->id],
        );
        $other = DriverManager::getConnection($this->db->getParams());
        try {
            $this->inbox->process(new ProcessStripeWebhook(StripeMode::TEST, $this->id, 0), function () use ($other): void {
                try {
                    $other->fetchOne("SELECT event_id FROM stripe_webhook_event WHERE mode = 'test' AND event_id = ? FOR UPDATE NOWAIT", [$this->id]);
                    self::fail('Le deuxième worker ne doit pas acquérir le verrou.');
                } catch (DriverException $exception) {
                    self::assertSame('55P03', $exception->getSQLState());
                }
            });
            self::assertSame('processed', $this->row()['status']);
        } finally {
            $other->close();
            $this->db->executeStatement("DELETE FROM stripe_webhook_event WHERE mode = 'test' AND event_id = ?", [$this->id]);
        }
    }

    public function testDoctrineRedeliversAnUnacknowledgedMessageAfterFailureArchiving(): void
    {
        $this->db->beginTransaction();
        $container = self::getContainer();
        $source = $container->get('messenger.transport.stripe_webhooks');
        $dispatcher = $container->get('event_dispatcher');
        $archiveSize = $this->queueSize('stripe_webhooks_failed');
        self::assertTrue($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        $claimed = iterator_to_array($source->get(), false)[0];
        $message = $claimed->getMessage();
        self::assertSame($this->id, $message->eventId);

        $failure = new UnrecoverableMessageHandlingException('stripe_api');
        // Archive at -100, inbox listener at -150, then the worker rejects the original.
        $interrupt = static function (): never {
            throw new \RuntimeException('interrupted after archiving');
        };
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $interrupt, -125);
        try {
            $dispatcher->dispatch(new WorkerMessageFailedEvent($claimed, 'stripe_webhooks', $failure));
            self::fail('L’interruption doit se produire entre les deux listeners.');
        } catch (\RuntimeException $exception) {
            self::assertSame('interrupted after archiving', $exception->getMessage());
        } finally {
            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $interrupt);
        }
        self::assertSame($archiveSize + 1, $this->queueSize('stripe_webhooks_failed'));
        self::assertSame('pending', $this->row()['status']);
        self::assertSame([], iterator_to_array($source->get(), false));
        $this->db->executeStatement(
            "UPDATE messenger_messages SET delivered_at = CURRENT_TIMESTAMP - INTERVAL '16 minutes'
            WHERE queue_name = 'stripe_webhooks' AND body LIKE ?",
            ['%'.$this->id.'%'],
        );
        $redelivered = iterator_to_array($source->get(), false)[0];
        self::assertEquals($message, $redelivered->getMessage());
        $dispatcher->dispatch(new WorkerMessageFailedEvent($redelivered, 'stripe_webhooks', $failure));
        $source->reject($redelivered);
        self::assertSame('failed', $this->row()['status']);
        self::assertTrue($this->inbox->replay(StripeMode::TEST, $this->id, '00000000-0000-0000-0000-000000000001'));
        $this->inbox->process($message, static fn () => self::fail('La génération archivée doit rester inactive.'));
    }

    public function testStalePendingEventCanBeRequeuedEvenIfItsSourceMessageIsGone(): void
    {
        $this->db->beginTransaction();
        $actor = '00000000-0000-0000-0000-000000000001';
        self::assertTrue($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        self::assertFalse($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        $this->db->executeStatement("UPDATE stripe_webhook_event SET queued_at = CURRENT_TIMESTAMP - INTERVAL '31 minutes' WHERE event_id = ?", [$this->id]);
        $this->inbox->recordFailure(new ProcessStripeWebhook(StripeMode::TEST, $this->id, 0), true, 'stripe_api');
        self::assertFalse($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        $this->db->executeStatement("UPDATE stripe_webhook_event SET queued_at = CURRENT_TIMESTAMP - INTERVAL '31 minutes' WHERE event_id = ?", [$this->id]);
        $this->db->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'stripe_webhooks' AND body LIKE ?", ['%'.$this->id.'%']);
        $before = $this->queueSize('stripe_webhooks');

        self::assertTrue($this->inbox->monitor(StripeMode::TEST, $this->id)[0]['replayable']);
        self::assertTrue($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        self::assertFalse($this->inbox->replay(StripeMode::TEST, $this->id, $actor));
        $this->inbox->recordFailure(new ProcessStripeWebhook(StripeMode::TEST, $this->id, 0), false, 'stripe_api');
        self::assertSame('pending', $this->row()['status']);
        self::assertSame(1, (int) $this->row()['generation']);
        self::assertSame($before + 1, $this->queueSize('stripe_webhooks'));
    }

    public function testRetentionPreservesDeduplicationAfterRemovingTheProjection(): void
    {
        $this->db->beginTransaction();
        $this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']);
        $this->db->executeStatement("UPDATE stripe_webhook_event SET received_at = CURRENT_TIMESTAMP - INTERVAL '36 days' WHERE event_id = ?", [$this->id]);
        self::assertGreaterThanOrEqual(1, $this->inbox->prune());
        self::assertSame('expired', $this->row()['status']);
        self::assertNull($this->row()['projection']);
        self::assertFalse($this->inbox->store(StripeMode::TEST, $this->id, 'refund.created', ['id' => 're_test']));
        $this->db->executeStatement("UPDATE stripe_webhook_event SET received_at = CURRENT_TIMESTAMP - INTERVAL '91 days' WHERE event_id = ?", [$this->id]);
        $this->inbox->prune();
        self::assertFalse($this->row());
    }

    private function row(): array|false
    {
        return $this->db->fetchAssociative("SELECT * FROM stripe_webhook_event WHERE mode = 'test' AND event_id = ?", [$this->id]);
    }

    private function queueSize(string $queue): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }
}
