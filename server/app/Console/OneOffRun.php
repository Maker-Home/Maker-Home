<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\PublicId;

/**
 * How one run of a one-off script was asked for: whether it is a dry run, and the person a write is
 * made for (OPS-31).
 */
final readonly class OneOffRun
{
    /**
     * How the run was asked for.
     *
     * @param  bool  $dryRun  Whether to write nothing and only say what would change.
     * @param  ?PublicId  $forPerson  The person the change is made for; always set when not a dry run, but for a script that acts for nobody.
     * @param  bool  $forNobody  Whether the script acts for nobody, writing no record through the audit path.
     *
     * @throws \LogicException For a write run that names nobody, of a script that acts for a person.
     */
    public function __construct(
        public bool $dryRun,
        public ?PublicId $forPerson,
        public bool $forNobody = false,
    ) {
        if (! $dryRun && $forPerson === null && ! $forNobody) {
            throw new \LogicException('A write run of a one-off script names the person it is made for (OPS-31).');
        }
    }
}
