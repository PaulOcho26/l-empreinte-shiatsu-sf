<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126153000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associe les achats de cartes cadeaux à une session Checkout et à un PaymentIntent uniques.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD stripe_checkout_session_id VARCHAR(255) DEFAULT NULL, ADD stripe_payment_intent_id VARCHAR(255) DEFAULT NULL, ADD checkout_started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6D28840D5A18FBC7 ON payment (stripe_checkout_session_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6D28840DFC72F97E ON payment (stripe_payment_intent_id)');
        $this->addSql(<<<'SQL'
            ALTER TABLE payment ADD CONSTRAINT chk_payment_stripe_test_checkout CHECK (
                (checkout_started_at IS NULL OR gift_card_request_key IS NOT NULL)
                AND (
                    stripe_checkout_session_id IS NULL
                    OR (checkout_started_at IS NOT NULL AND left(stripe_checkout_session_id, 8) = 'cs_test_')
                )
                AND (
                    stripe_payment_intent_id IS NULL
                    OR (stripe_checkout_session_id IS NOT NULL AND status IN ('CONFIRMED', 'REFUNDED'))
                )
                AND (
                    checkout_started_at IS NULL
                    OR status <> 'CONFIRMED'
                    OR (stripe_payment_intent_id IS NOT NULL AND gift_card_id IS NOT NULL)
                )
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les références Stripe ne doivent pas être perdues.');
    }
}
