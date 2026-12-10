<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Registre des déclarations de rétractation des cartes cadeaux.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE gift_card_withdrawal (
                id VARCHAR(32) PRIMARY KEY,
                mode VARCHAR(4) NOT NULL CHECK (mode IN ('test', 'live')),
                purchaser_name VARCHAR(120) NOT NULL,
                purchaser_email VARCHAR(254) NOT NULL,
                contract_reference VARCHAR(500) NOT NULL,
                received_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                acknowledged_at TIMESTAMPTZ,
                merchant_notified_at TIMESTAMPTZ,
                processed_at TIMESTAMPTZ,
                processed_by VARCHAR(254),
                processing_note VARCHAR(1000),
                CHECK (id ~ '^[0-9a-f]{32}$')
            )
            SQL);

        $this->addSql('CREATE INDEX idx_gift_card_withdrawal_monitor ON gift_card_withdrawal (mode, processed_at, received_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Les déclarations de rétractation doivent être conservées.'
        );
    }
}
