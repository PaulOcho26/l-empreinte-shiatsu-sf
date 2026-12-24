<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le solde fractionnable et la journalisation anti-rejeu des cartes cadeaux.';
    }

    public function up(Schema $schema): void
    {
        // Solde initial : montant facial pour les cartes non utilisées,
        // zéro pour les cartes déjà utilisées.
        $this->addSql('ALTER TABLE gift_card ADD remaining_amount_cents BIGINT DEFAULT NULL');

        $this->addSql("
            UPDATE gift_card
            SET remaining_amount_cents = CASE
                WHEN status = 'USED' THEN 0
                ELSE ROUND(amount * 100)::BIGINT
            END
        ");

        $this->addSql('ALTER TABLE gift_card ALTER COLUMN remaining_amount_cents SET NOT NULL');

        $this->addSql("
            ALTER TABLE gift_card
            ADD CONSTRAINT chk_gift_card_remaining_range
            CHECK (
                remaining_amount_cents >= 0
                AND remaining_amount_cents <= ROUND(amount * 100)::BIGINT
            )
        ");

        $this->addSql("
            ALTER TABLE gift_card
            ADD CONSTRAINT chk_gift_card_used_zero_balance
            CHECK (status <> 'USED' OR remaining_amount_cents = 0)
        ");

        $this->addSql("
            ALTER TABLE gift_card
            ADD CONSTRAINT chk_gift_card_available_positive_balance
            CHECK (status <> 'AVAILABLE' OR remaining_amount_cents > 0)
        ");

        // Extension du journal existant ; les anciennes lignes restent NULL.
        $this->addSql('ALTER TABLE gift_card_operation ADD amount_cents BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE gift_card_operation ADD balance_after_cents BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE gift_card_operation ADD request_key VARCHAR(32) DEFAULT NULL');

        $this->addSql("
            ALTER TABLE gift_card_operation
            ADD CONSTRAINT chk_gift_card_operation_amount_balance
            CHECK (
                (amount_cents IS NULL AND balance_after_cents IS NULL)
                OR
                (
                    amount_cents IS NOT NULL
                    AND balance_after_cents IS NOT NULL
                    AND amount_cents > 0
                    AND balance_after_cents >= 0
                )
            )
        ");

        $this->addSql("
            ALTER TABLE gift_card_operation
            ADD CONSTRAINT chk_gift_card_operation_request_key
            CHECK (request_key IS NULL OR request_key ~ '^[a-f0-9]{32}$')
        ");

        $this->addSql("
            CREATE UNIQUE INDEX uniq_gift_card_operation_request
            ON gift_card_operation (card_id, request_key)
        ");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
