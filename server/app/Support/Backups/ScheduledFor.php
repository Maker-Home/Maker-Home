<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Contracts\ActorContext;
use App\Support\PublicId;

/**
 * The person a scheduled backup or restore test is for (docs/design.md AUD-4): the one a person's
 * scheduled row names, as the scheduler acts for them; nobody for a built-in run.
 */
final readonly class ScheduledFor
{
    /**
     * The person the work now running is done for, if any.
     *
     * @param  ActorContext  $actors  Who is acting.
     */
    public static function person(ActorContext $actors): ?PublicId
    {
        $for = $actors->current()?->forPersonId;
        $read = $for === null ? null : PublicId::fromText($for);

        return $read instanceof PublicId ? $read : null;
    }
}
