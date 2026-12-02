<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202010003SchemaCollections extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $tables = $schema->getTables();
        foreach ($tables as $table) {
            if ($table->hasColumn('private_data')) {
                $table->dropColumn('private_data');
            }
        }
    }
}
