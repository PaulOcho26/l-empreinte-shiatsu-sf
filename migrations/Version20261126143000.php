<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enregistre les achats de cartes cadeaux en attente et les protège des soumissions répétées.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ALTER payer_id DROP NOT NULL');
        $this->addSql('ALTER TABLE payment ADD gift_card_request_key VARCHAR(32) DEFAULT NULL, ADD expected_amount_cents BIGINT, ADD gift_card_details JSONB, ADD gift_card_id INT');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6D28840D68A2D504 ON payment (gift_card_request_key)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6D28840D2696A98F ON payment (gift_card_id)');
        $this->addSql('ALTER TABLE payment ADD CONSTRAINT FK_6D28840D2696A98F FOREIGN KEY (gift_card_id) REFERENCES gift_card (id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE payment ADD CONSTRAINT chk_payment_gift_card_purchase CHECK (
                (
                    gift_card_request_key IS NULL
                    AND expected_amount_cents IS NULL
                    AND gift_card_details IS NULL
                    AND gift_card_id IS NULL
                    AND payer_id IS NOT NULL
                )
                OR (
                    gift_card_request_key IS NOT NULL
                    AND gift_card_request_key ~ '^[0-9a-f]{32}$'
                    AND expected_amount_cents IS NOT NULL
                    AND expected_amount_cents > 0
                    AND amount * 100 = expected_amount_cents
                    AND gift_card_details IS NOT NULL
                    AND jsonb_typeof(gift_card_details) = 'object'
                    AND status IN ('PENDING', 'CONFIRMED', 'FAILED', 'EXPIRED', 'CANCELLED', 'REFUNDED')
                    AND (gift_card_id IS NULL OR status IN ('CONFIRMED', 'REFUNDED'))
                )
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le schéma précédent ne peut pas conserver les achats invités et leur personnalisation.');
    }
}
