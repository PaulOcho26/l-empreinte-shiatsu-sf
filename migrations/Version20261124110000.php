<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les coordonnées de l’acheteur, les statuts et l’unicité du code des cartes cadeaux.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE gift_card IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                card_count bigint;
                duplicate_count bigint;
            BEGIN
                SELECT COUNT(*) INTO card_count FROM gift_card;
                SELECT COUNT(*) INTO duplicate_count
                    FROM (SELECT code FROM gift_card GROUP BY code HAVING COUNT(*) > 1) duplicates;
                IF duplicate_count > 0 THEN
                    RAISE EXCEPTION 'Migration des cartes cadeaux interrompue : % code(s) en double sur % carte(s).',
                        duplicate_count, card_count;
                END IF;
            END
            $$;
            SQL);
        $this->addSql('ALTER TABLE gift_card ADD purchaser_name VARCHAR(255), ADD purchaser_email VARCHAR(255), ADD status VARCHAR(10)');
        $this->addSql(<<<'SQL'
            UPDATE gift_card AS card
            SET purchaser_name = TRIM(CONCAT_WS(' ', buyer.first_name, buyer.last_name)),
                purchaser_email = buyer.email,
                status = CASE
                    WHEN card.is_used THEN 'USED'
                    ELSE 'AVAILABLE'
                END
            FROM "user" AS buyer
            WHERE card.purchaser_id = buyer.id
            SQL);
        $this->addSql('ALTER TABLE gift_card ALTER purchaser_name SET NOT NULL, ALTER purchaser_email SET NOT NULL, ALTER status SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_E4696A8E77153098 ON gift_card (code)');
        $this->addSql('ALTER TABLE gift_card DROP CONSTRAINT FK_E4696A8EED255ED6, ALTER purchaser_id DROP NOT NULL');
        $this->addSql('ALTER TABLE gift_card ADD CONSTRAINT FK_E4696A8EED255ED6 FOREIGN KEY (purchaser_id) REFERENCES "user" (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE gift_card DROP is_used');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le schéma précédent ne peut pas représenter les achats sans compte ni tous les statuts.');
    }
}
