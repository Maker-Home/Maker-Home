<?php

declare(strict_types=1);

namespace App\Enums\Services;

/**
 * Where a holding of an extra service stands on a day (docs/design.md SVC-4, SVC-8), derived from its paid
 * spans, its service's grace and what was asked of it, as standing is, and never stored (P6).
 */
enum ServiceHoldingState: string
{
    /** Paid through the day, or taken and its first charge not yet settled. */
    case Active = 'active';

    /** Its last paid day has passed, and it is still within its service's grace. */
    case Grace = 'grace';

    /** Its grace has passed with nothing more paid; its unit, where it has one, is still held until found empty. */
    case Expired = 'expired';

    /** Ended: its take was undone, its member asked to end it and what was paid has run out, or its unit was found empty. */
    case Ended = 'ended';
}
