<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260105000001DynamicSqlAndHeredoc extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("SET lock_timeout = '2s'");

        // Statically resolvable heredoc, nowdoc, and literal concatenation:
        $this->addSql(<<<'SQL'
            DROP TABLE old_nowdoc_table
        SQL);

        $this->addSql(<<<SQL
            TRUNCATE TABLE old_heredoc_table
        SQL);

        $this->addSql('ALTER TABLE ' . 'users ' . 'DROP COLUMN legacy_concat');

        // Unanalyzable dynamic SQL (fail-closed):
        $dynamicSql = 'DROP TABLE runtime_table';
        $this->addSql($dynamicSql);

        $table = 'events';
        $this->addSql("DROP TABLE {$table}");

        $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN x', $table));

        $args = ['DROP TABLE unpacked'];
        $this->addSql(...$args);
    }
}
