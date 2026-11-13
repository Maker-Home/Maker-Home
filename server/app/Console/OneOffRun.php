<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\PublicId;

/**
 * How one run of a one-off script was asked for: whether it is a dry run, and the person a write is
 * made for (docs/design.md OPS-31).
 */
final readonly class OneOffRun
{
    /**
     * @param  bool  $dryRun  Whether to write nothing and only say what would change.
     * @param  ?PublicId  $forPerson  The person the change is made for; always set when not a dry run.
     *
     * @throws \LogicException For a write run that names nobody.
     */
    public function __construct(
        public bool $dryRun,
        public ?PublicId $forPerson,
    ) {
        if (! $dryRun && $forPerson === null) {
            throw new \LogicException('A write run of a one-off script names the person it is made for (OPS-31).');
        }
    }
}
