<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202010001FetchWrites extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->connection->fetchAllAssociative('DELETE FROM orders RETURNING id');
        $this->connection->fetchOne('WITH removed AS (DELETE FROM events RETURNING id) SELECT count(*) FROM removed');
        $this->addSql('DROP TABLE retired_orders');
    }
}
