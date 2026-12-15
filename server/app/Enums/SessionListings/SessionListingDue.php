<?php

declare(strict_types=1);

namespace App\Enums\SessionListings;

/**
 * What a listing of a session needs at its place now (docs/design.md EVT-13, EVT-38), worked out each time
 * and never kept.
 */
enum SessionListingDue: string
{
    /** The session is to be posted there, as a new listing. */
    case Post = 'post';

    /** What was posted there is to be changed to say what the session now says. */
    case Change = 'change';

    /** What was posted there is to be canceled, because the session is canceled or the place is switched off for it. */
    case Cancel = 'cancel';
}
