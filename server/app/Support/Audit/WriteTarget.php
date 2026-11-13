<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\WriteVerb;

/**
 * One table a statement writes, and how.
 */
final readonly class WriteTarget
{
    /**
     * @param  string  $table  The table's name as PostgreSQL knows it: unqualified, case folded unless quoted.
     * @param  WriteVerb  $verb  How it is written.
     */
    public function __construct(
        public string $table,
        public WriteVerb $verb,
    ) {}
}
