<?php

declare(strict_types=1);

namespace App\Helper;

final class NotAMigration
{
    public function up(): void
    {
        // Regular class should not be treated as a Doctrine migration
    }
}
