<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;

final class Version20261202010004ExternalParent extends \App\Migrations\ProjectMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE orders');
    }
}
