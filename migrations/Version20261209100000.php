<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associe chaque achat de carte cadeau à son mode Stripe immuable.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD stripe_mode VARCHAR(4) DEFAULT NULL');
        $this->addSql("UPDATE payment SET stripe_mode = 'test' WHERE gift_card_request_key IS NOT NULL");
        $this->addSql('ALTER TABLE payment DROP CONSTRAINT chk_payment_stripe_test_checkout');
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
                    OR (stripe_checkout_session_id IS NOT NULL AND status IN ('CONFIRMED', 'REFUNDED'))
                )
                AND (
                    checkout_started_at IS NULL
                    OR status <> 'CONFIRMED'
                    OR (stripe_payment_intent_id IS NOT NULL AND gift_card_id IS NOT NULL)
                )
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION prevent_payment_stripe_mode_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.stripe_mode IS DISTINCT FROM OLD.stripe_mode THEN
                    RAISE EXCEPTION 'The Stripe mode of a payment is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER payment_stripe_mode_immutable
            BEFORE UPDATE ON payment FOR EACH ROW
            EXECUTE FUNCTION prevent_payment_stripe_mode_change()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les modes Stripe enregistrés doivent être conservés.');
    }
}
