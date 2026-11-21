<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\CalendarEvent;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\OfferedPlugins;
use App\Services\Checkout\PaymentChoice;

/**
 * The ways to pay a form that opens a purchase of seats at an event and starts its checkout in one press
 * draws (docs/design.md PAY-4): the member's "Another card", the visitor's first step, and "Take the seat"
 * of a waiting list. They are the plugins offered for the use the event's whole answer names for that
 * purchase (`checkoutUse` and `savesMethod`), read before the purchase exists. Where the event gives
 * neither, no purchase of seats at it asks a checkout, and nothing is drawn. The press reads the choice
 * against the purchase it opened ({@see CheckoutStarts::plugin()}).
 */
final class EventPaymentChoice
{
    /**
     * The choice of one such form.
     *
     * @param  OfferedPlugins  $offered  The plugins offered, read once for each use of the page.
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @param  ?string  $shownWhen  The rule of the choice of the form it is shown under; null for always.
     */
    public static function of(OfferedPlugins $offered, CalendarEvent $event, ?string $shownWhen = null): PaymentChoice
    {
        if ($event->checkoutUse === null || $event->savesMethod === null) {
            return PaymentChoice::none();
        }

        return $offered->choice($event->checkoutUse, $event->savesMethod, $shownWhen);
    }
}
