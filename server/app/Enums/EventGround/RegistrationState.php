<?php

declare(strict_types=1);

namespace App\Enums\EventGround;

/**
 * Where a registration for an event stands (docs/design.md EVT-3, EVT-7, P6), worked out from its moments
 * and never stored: canceled from its moment of canceling, confirmed from its moment of confirming, and
 * awaiting payment before that.
 */
enum RegistrationState: string
{
    /** It holds a seat, and its payment has not been recorded yet. */
    case AwaitingPayment = 'awaitingPayment';

    /** It holds a seat, and nothing is left to pay for it. */
    case Confirmed = 'confirmed';

    /** It was canceled, and its seat is free. */
    case Canceled = 'canceled';
}
