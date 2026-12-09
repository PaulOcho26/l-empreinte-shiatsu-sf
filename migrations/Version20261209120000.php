<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Journal transactionnel des événements Stripe des cartes cadeaux.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE stripe_webhook_event (
                mode VARCHAR(4) NOT NULL CHECK (mode IN ('test', 'live')),
                event_id VARCHAR(255) NOT NULL,
                event_type VARCHAR(255) NOT NULL,
                projection JSONB,
                status VARCHAR(10) NOT NULL CHECK (status IN ('pending', 'processed', 'failed', 'expired')),
                generation INTEGER NOT NULL DEFAULT 0 CHECK (generation >= 0),
                received_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                queued_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                finished_at TIMESTAMPTZ,
                failure_count INTEGER NOT NULL DEFAULT 0 CHECK (failure_count >= 0),
                last_error VARCHAR(24),
                replayed_by UUID,
                PRIMARY KEY (mode, event_id),
                CHECK ((projection IS NOT NULL) = (status IN ('pending', 'failed'))),
                CHECK (projection IS NULL OR jsonb_typeof(projection) = 'object'),
                CHECK ((finished_at IS NULL) = (status = 'pending'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_stripe_webhook_monitor ON stripe_webhook_event (mode, status, received_at DESC, event_id DESC)');
        $this->addSql('CREATE INDEX idx_stripe_webhook_retention ON stripe_webhook_event (received_at)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les événements Stripe en attente et leur historique doivent être conservés.');
    }
}
