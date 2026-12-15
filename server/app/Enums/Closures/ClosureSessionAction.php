<?php

declare(strict_types=1);

namespace App\Enums\Closures;

/**
 * What a closure does to one session of its period, as the board chooses (docs/design.md EVT-27, D107). A
 * session of the period that is not named is kept as it is.
 */
enum ClosureSessionAction: string
{
    /** Cancel it, as an admin's cancel does: everyone registered is told and refunded. */
    case Cancel = 'cancel';

    /** Ask its instructors to decide: they ask for it to be canceled, and an admin decides. */
    case AskInstructor = 'askInstructor';
}
