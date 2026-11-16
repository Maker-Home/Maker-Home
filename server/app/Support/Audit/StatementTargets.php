<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\StatementType;

/**
 * What one text sent to the database does: its type, and for a write, every table it writes.
 *
 * A text of several statements is the sum of them: opaque when any part is, a write when any part
 * writes, with the targets of every part.
 */
final readonly class StatementTargets
{
    /**
     * @param  StatementType  $type  What it does.
     * @param  list<WriteTarget>  $targets  The tables written; empty unless the type is a write.
     */
    public function __construct(
        public StatementType $type,
        public array $targets = [],
    ) {}
}
