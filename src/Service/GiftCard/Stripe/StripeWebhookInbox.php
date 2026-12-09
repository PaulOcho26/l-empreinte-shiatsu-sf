<?php

namespace App\Service\GiftCard\Stripe;

use App\Enum\StripeMode;
use App\Message\ProcessStripeWebhook;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

final class StripeWebhookInbox
{
    private const REPLAYABLE = <<<'SQL'
        received_at > CURRENT_TIMESTAMP - INTERVAL '35 days'
        AND (status = 'failed' OR (status = 'pending' AND queued_at <= CURRENT_TIMESTAMP - INTERVAL '30 minutes'))
        SQL;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')]
        private readonly Connection $connection,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function store(StripeMode $mode, string $eventId, string $type, #[\SensitiveParameter] ?array $projection): bool
    {
        return $this->connection->transactional(function () use ($mode, $eventId, $type, $projection): bool {
            $inserted = $this->connection->executeStatement(<<<'SQL'
                INSERT INTO stripe_webhook_event (mode, event_id, event_type, projection, status, finished_at)
                VALUES (:mode, :id, :type, :projection, :status, CASE WHEN :ignored THEN CURRENT_TIMESTAMP END)
                ON CONFLICT (mode, event_id) DO NOTHING
                SQL, [
                'mode' => $mode->value,
                'id' => $eventId,
                'type' => $type,
                'projection' => $projection,
                'status' => $projection === null ? 'processed' : 'pending',
                'ignored' => $projection === null,
            ], ['projection' => Types::JSONB, 'ignored' => Types::BOOLEAN]);
            if ((int) $inserted === 0) {
                return false;
            }
            if ($projection !== null) {
                $this->bus->dispatch(new ProcessStripeWebhook($mode, $eventId, 0));
            }

            return true;
        });
    }

    public function process(ProcessStripeWebhook $message, callable $process): void
    {
        $this->connection->transactional(function () use ($message, $process): void {
            $event = $this->connection->fetchAssociative(<<<'SQL'
                SELECT event_type, projection FROM stripe_webhook_event
                WHERE mode = ? AND event_id = ? AND generation = ? AND status = 'pending'
                FOR UPDATE
                SQL, [$message->mode->value, $message->eventId, $message->generation]);
            if ($event === false) {
                return;
            }

            $process([
                'type' => $event['event_type'],
                'livemode' => $message->mode->isLive(),
                'data' => ['object' => json_decode($event['projection'], true, flags: JSON_THROW_ON_ERROR)],
            ]);

            $this->connection->executeStatement(<<<'SQL'
                UPDATE stripe_webhook_event
                SET status = 'processed', projection = NULL, last_error = NULL, finished_at = CURRENT_TIMESTAMP
                WHERE mode = ? AND event_id = ?
                SQL, [$message->mode->value, $message->eventId]);
        });
    }

    public function recordFailure(ProcessStripeWebhook $message, bool $willRetry, string $error): void
    {
        $this->connection->executeStatement(<<<'SQL'
            UPDATE stripe_webhook_event
            SET status = :status, last_error = :error, failure_count = failure_count + 1,
                finished_at = CASE WHEN :retry THEN NULL ELSE CURRENT_TIMESTAMP END,
                queued_at = CASE WHEN :retry THEN CURRENT_TIMESTAMP ELSE queued_at END
            WHERE mode = :mode AND event_id = :id AND generation = :generation AND status = 'pending'
            SQL, [
            'status' => $willRetry ? 'pending' : 'failed',
            'error' => $error,
            'retry' => $willRetry,
            'mode' => $message->mode->value,
            'id' => $message->eventId,
            'generation' => $message->generation,
        ], ['retry' => Types::BOOLEAN]);
    }

    public function replay(StripeMode $mode, string $eventId, string $actorId): bool
    {
        return $this->connection->transactional(function () use ($mode, $eventId, $actorId): bool {
            $replayable = self::REPLAYABLE;
            $generation = $this->connection->fetchOne(<<<SQL
                UPDATE stripe_webhook_event
                SET status = 'pending', generation = generation + 1, queued_at = CURRENT_TIMESTAMP,
                    finished_at = NULL, last_error = NULL, failure_count = 0, replayed_by = :actor
                WHERE mode = :mode AND event_id = :id AND ($replayable)
                RETURNING generation
                SQL, ['mode' => $mode->value, 'id' => $eventId, 'actor' => $actorId]);
            if ($generation === false) {
                return false;
            }

            $this->bus->dispatch(new ProcessStripeWebhook($mode, $eventId, (int) $generation));

            return true;
        });
    }

    public function monitor(StripeMode $mode, ?string $eventId = null): array
    {
        $replayable = self::REPLAYABLE;

        return $this->connection->fetchAllAssociative(<<<SQL
            SELECT event_id, event_type, status, received_at, queued_at, last_error, failure_count, generation,
                ($replayable) AS replayable
            FROM stripe_webhook_event
            WHERE mode = :mode AND (CAST(:id AS VARCHAR) IS NULL OR event_id = CAST(:id AS VARCHAR))
            ORDER BY CASE WHEN ($replayable) THEN 0 WHEN status = 'pending' THEN 1 ELSE 2 END,
                received_at DESC, event_id DESC
            LIMIT 100
            SQL, ['mode' => $mode->value, 'id' => $eventId]);
    }

    public function prune(): int
    {
        return $this->connection->transactional(function (): int {
            $expired = $this->connection->executeStatement(<<<'SQL'
                UPDATE stripe_webhook_event SET status = 'expired', projection = NULL, finished_at = CURRENT_TIMESTAMP
                WHERE status IN ('pending', 'failed') AND received_at <= CURRENT_TIMESTAMP - INTERVAL '35 days'
                SQL);
            $this->connection->executeStatement(<<<'SQL'
                DELETE FROM stripe_webhook_event WHERE received_at <= CURRENT_TIMESTAMP - INTERVAL '90 days'
                SQL);
            $this->connection->executeStatement(<<<'SQL'
                DELETE FROM messenger_messages
                WHERE queue_name IN ('stripe_webhooks', 'stripe_webhooks_failed')
                    AND created_at <= CURRENT_TIMESTAMP - INTERVAL '90 days'
                SQL);

            return $expired;
        });
    }
}
