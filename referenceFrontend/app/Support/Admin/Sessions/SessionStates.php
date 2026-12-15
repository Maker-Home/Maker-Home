<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\SessionState;

/**
 * The states an admin's list of sessions asks for where it names none of its own (docs/design.md ADM-1,
 * API-25): every state, so that the list holds drafts, private and canceled sessions beside the published
 * ones, since listSessions without a state lists the calendar's alone.
 */
final class SessionStates
{
    /**
     * Every state, as listSessions takes several: their values with a comma between.
     */
    public static function every(): string
    {
        return implode(',', array_map(static fn (SessionState $state): string => $state->value, SessionState::cases()));
    }
}
