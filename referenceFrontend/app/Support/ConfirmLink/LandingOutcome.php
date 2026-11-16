<?php

declare(strict_types=1);

namespace App\Support\ConfirmLink;

/**
 * What became of a reauthentication's emailed link when it landed on the frontend (docs/design.md SEC-59,
 * R91), which the page the browser is sent on to draws.
 */
enum LandingOutcome: string
{
    /** The link was opened in the browser signed in to the session that asked: the press may give it. */
    case Opened = 'opened';

    /** The link was opened in a browser that is not signed in to the session that asked. Nothing was given. */
    case Elsewhere = 'elsewhere';

    /** The link is used, has run out, or its reauthentication waits no more. */
    case NotWorking = 'notWorking';

    /** The API refused to open it for another reason, which the page shows in the API's words. */
    case Refused = 'refused';
}
