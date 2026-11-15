<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Enums\Activity\ActivityKind;

/**
 * One line of a page of a person's activity, with the kind of the source that gave it (docs/design.md
 * ADM-2, R525).
 */
final readonly class ActivityEntry
{
    /**
     * @param  ActivityKind  $kind  The kind of its source.
     * @param  ActivityLine  $line  The line as the source gave it.
     */
    public function __construct(
        public ActivityKind $kind,
        public ActivityLine $line,
    ) {}
}
