<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Separe les articles du Blog et du Sanctuaire.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE article ADD section VARCHAR(20) DEFAULT 'sanctuary' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
