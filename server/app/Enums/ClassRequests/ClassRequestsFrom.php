<?php

declare(strict_types=1);

namespace App\Enums\ClassRequests;

/**
 * Who may ask for a class (docs/design.md EVT-17, question 25), the value of the setting `classRequestsFrom`.
 */
enum ClassRequestsFrom: string
{
    /** Every person signed in, member or not. */
    case Everyone = 'everyone';

    /** Only a person whose membership is in good standing or in grace. */
    case Members = 'members';
}
