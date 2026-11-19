<?php

declare(strict_types=1);

namespace App\Enums\EventListings;

/**
 * What a listing of an event needs at its place now (docs/design.md EVT-13, EVT-38), worked out each time
 * and never kept.
 */
enum EventListingDue: string
{
    /** The event is to be posted there, as a new listing. */
    case Post = 'post';

    /** What was posted there is to be changed to say what the event now says. */
    case Change = 'change';

    /** What was posted there is to be canceled, because the event is canceled or the place is switched off for it. */
    case Cancel = 'cancel';
}
