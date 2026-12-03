<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202010006LiteralAndSchemaReads extends AbstractMigration
{
    private Connection $db;

    public function preUp(Schema $schema): void
    {
        $this->db = $this->connection;
    }

    public function up(Schema $schema): void
    {
        $this->db->fetchOne('SELECT 1');
        $this->connection->fetchAssociative(query: "SELECT -2.5 AS number, NULL AS missing, 'DELETE FROM orders;' AS note");
        $this->connection->fetchFirstColumn("SELECT attname FROM pg_attribute WHERE attrelid = 'users'::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum");
        $this->connection->fetchOne("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'users'");
        foreach ($schema->getTables() as $table) {
            $this->write($table->getName());
        }
        $storedOnly = fn () => $this->connection->fetchOne('DELETE FROM orders RETURNING id');
        $this->addSql('SELECT 1');
    }
}
