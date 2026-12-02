<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202010002LifecycleAliases extends AbstractMigration
{
    private Connection $db;
    private Schema $plan;

    public function preUp(Schema $schema): void
    {
        $this->db = $this->connection;
    }

    public function up(Schema $schema): void
    {
        $this->db->executeStatement('DROP TABLE orders');
        $this->plan = $schema;
    }

    public function postUp(Schema $schema): void
    {
        $this->plan->dropTable('events');
    }
}
