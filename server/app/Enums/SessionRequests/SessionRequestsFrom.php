<?php

declare(strict_types=1);

namespace App\Enums\SessionRequests;

/**
 * Who may ask for a session (docs/design.md EVT-17, question 25), the value of the setting `sessionRequestsFrom`.
 */
enum SessionRequestsFrom: string
{
    /** Every person signed in, member or not. */
    case Everyone = 'everyone';

    /** Only a person whose membership is in good standing or in grace. */
    case Members = 'members';
}
