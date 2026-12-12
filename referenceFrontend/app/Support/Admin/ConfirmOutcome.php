<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * Why an answer of the dialog that confirms it is you was not given (docs/design.md SEC-59, SEC-21,
 * R91), each drawn as a page of its own (App\Services\Admin\ConfirmResponses). Nothing was sent for any
 * of them.
 */
enum ConfirmOutcome: string
{
    /** The answer was already sent once: a second press of Confirm. */
    case AlreadySent = 'alreadySent';

    /** Nothing of the person's waits under the state, at this address. */
    case NothingWaits = 'nothingWaits';

    /** The API could not say who is signed in, so nothing was taken and the form still waits. */
    case Unreachable = 'unreachable';

    /** The server said the browser is not signed in there to the session that asked: sign in again. */
    case SignInAgain = 'signInAgain';
}
