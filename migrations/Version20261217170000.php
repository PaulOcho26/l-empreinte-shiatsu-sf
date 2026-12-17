<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserve la duree propre a chaque rendez-vous.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE appointment ADD duration_minutes INT');
        $this->addSql('UPDATE appointment a SET duration_minutes = t.duration FROM treatment t WHERE a.treatment_id = t.id AND t.duration > 0');
        $this->addSql('ALTER TABLE appointment ALTER COLUMN duration_minutes SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
