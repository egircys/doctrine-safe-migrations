<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202000021UnsafeNewTableOptionsAndExactPredicate extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE child (id INT PRIMARY KEY, parent_id INT, bio TEXT)');
        $this->addSql('ALTER TABLE child ADD COLUMN email VARCHAR(100), ALGORITHM=INSTANT, LOCK=NONE');
        $this->addSql('ALTER TABLE child ADD FOREIGN KEY (parent_id) REFERENCES parent (id), ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE child ADD COLUMN plus_one INT GENERATED ALWAYS AS (id + 1) STORED, ALGORITHM=INPLACE, LOCK=NONE');
        $this->addSql('ALTER TABLE child ADD FULLTEXT INDEX ft_bio (bio), ALGORITHM=INPLACE, LOCK=NONE');

        $this->addSql('CREATE TABLE seeded (id INT)');
        $this->addSql('INSERT INTO seeded (id) VALUES (1), (1)');
        $this->addSql('ALTER TABLE seeded ADD PRIMARY KEY (id), ALGORITHM=INPLACE, LOCK=NONE');

        // These distinct exact integer literals do not round to the same SQL value.
        $this->addSql('DELETE FROM users WHERE 9007199254740992 <> 9007199254740993');
    }
}
