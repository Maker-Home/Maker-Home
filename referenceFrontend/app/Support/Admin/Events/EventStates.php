<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\EventState;

/**
 * The states an admin's list of events asks for where it names none of its own (docs/design.md ADM-1,
 * API-25): every state, so that the list holds drafts, private and canceled events beside the published
 * ones, since listEvents without a state lists the calendar's alone.
 */
final class EventStates
{
    /**
     * Every state, as listEvents takes several: their values with a comma between.
     */
    public static function every(): string
    {
        return implode(',', array_map(static fn (EventState $state): string => $state->value, EventState::cases()));
    }
}
