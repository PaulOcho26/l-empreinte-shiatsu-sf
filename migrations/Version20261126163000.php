<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126163000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserve un PDF de référence et le suivi de livraison pour chaque carte émise.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gift_card_delivery (card_id INT NOT NULL, pdf BYTEA DEFAULT NULL, generated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, generation_failed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, send_failed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (card_id))');
        $this->addSql('ALTER TABLE gift_card_delivery ADD CONSTRAINT FK_65069E7C4ACC9A20 FOREIGN KEY (card_id) REFERENCES gift_card (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            ALTER TABLE gift_card_delivery ADD CONSTRAINT chk_gift_card_delivery_state CHECK (
                (pdf IS NULL) = (generated_at IS NULL)
                AND ((sent_at IS NULL AND send_failed_at IS NULL) OR generated_at IS NOT NULL)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les PDF de référence et le suivi de livraison doivent être conservés.');
    }
}
