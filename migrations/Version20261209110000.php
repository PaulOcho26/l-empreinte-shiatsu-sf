<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserve les remboursements Stripe et permet de suspendre l’émission d’un achat encaissé.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD stripe_refunds JSONB DEFAULT NULL');
        $this->addSql('ALTER TABLE payment DROP CONSTRAINT chk_payment_gift_card_purchase, DROP CONSTRAINT chk_payment_stripe_checkout');
        $this->addSql(<<<'SQL'
            ALTER TABLE payment ADD CONSTRAINT chk_payment_gift_card_purchase CHECK (
                (
                    gift_card_request_key IS NULL
                    AND expected_amount_cents IS NULL
                    AND gift_card_details IS NULL
                    AND gift_card_id IS NULL
                    AND stripe_refunds IS NULL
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
                    AND status IN ('PENDING', 'CONFIRMED', 'FAILED', 'EXPIRED', 'CANCELLED', 'REFUND_HOLD', 'REFUNDED')
                    AND (gift_card_id IS NULL OR status IN ('CONFIRMED', 'REFUNDED'))
                    AND (
                        stripe_refunds IS NULL
                        OR (jsonb_typeof(stripe_refunds) = 'object' AND stripe_payment_intent_id IS NOT NULL)
                    )
                )
            )
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE payment ADD CONSTRAINT chk_payment_stripe_checkout CHECK (
                (
                    (gift_card_request_key IS NULL AND stripe_mode IS NULL)
                    OR (gift_card_request_key IS NOT NULL AND stripe_mode IS NOT NULL AND stripe_mode IN ('test', 'live'))
                )
                AND (checkout_started_at IS NULL OR gift_card_request_key IS NOT NULL)
                AND (
                    stripe_checkout_session_id IS NULL
                    OR (
                        checkout_started_at IS NOT NULL
                        AND stripe_mode IS NOT NULL
                        AND left(stripe_checkout_session_id, 8) = ('cs_' || stripe_mode || '_')
                    )
                )
                AND (
                    stripe_payment_intent_id IS NULL
                    OR (stripe_checkout_session_id IS NOT NULL AND status IN ('CONFIRMED', 'REFUND_HOLD', 'REFUNDED'))
                )
                AND (
                    checkout_started_at IS NULL
                    OR status <> 'CONFIRMED'
                    OR (stripe_payment_intent_id IS NOT NULL AND gift_card_id IS NOT NULL)
                )
                AND (
                    status <> 'REFUND_HOLD'
                    OR (stripe_payment_intent_id IS NOT NULL AND stripe_refunds IS NOT NULL AND stripe_refunds <> '{}'::jsonb)
                )
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les suspensions et le rapprochement des remboursements doivent être conservés.');
    }
}
