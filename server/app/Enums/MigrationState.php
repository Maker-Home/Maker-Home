<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a database migration stands against the database: applied, or held by the code and waiting.
 */
enum MigrationState: string
{
    /** Applied: Laravel's record of migrations holds it. */
    case Applied = 'applied';

    /** Held by the code and not yet applied: the next upgrade applies it. */
    case Waiting = 'waiting';
}
