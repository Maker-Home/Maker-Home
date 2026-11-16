<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Enums\Activity\ActivityType;

/**
 * One line of a page of a person's activity, with the type of the source that gave it (docs/design.md
 * ADM-2, R525).
 */
final readonly class ActivityEntry
{
    /**
     * @param  ActivityType  $type  The type of its source.
     * @param  ActivityLine  $line  The line as the source gave it.
     */
    public function __construct(
        public ActivityType $type,
        public ActivityLine $line,
    ) {}
}
