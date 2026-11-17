<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Support\Ledger\DueItem;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * An event's seat and its materials as things anyone may ask the price of (docs/design.md EVT-3, PAY-17),
 * the registrations part's two entries in {@see QuotableThings}: named by the event's id, the seat at the
 * member's price, which is what a member's registration pays, and the materials at the event's fee. Only
 * an event people register for here that is published, not canceled and not over is answered; a draft, a
 * private event and one with no such price are answered as nothing.
 */
final readonly class RegistrationQuotes
{
    /**
     * @param  EventBook  $events  The events.
     */
    public function __construct(private EventBook $events) {}

    /**
     * A seat at the event an ask names, at the member's price.
     *
     * @param  QuoteAsk  $ask  The event's public id; an ask with an amount names nothing.
     */
    public function seat(QuoteAsk $ask): ?DueItem
    {
        $event = $this->offered($ask);
        $price = $event === null ? null : $this->events->rulesOf($event)->memberPrice;

        return $event === null || $price === null ? null : new DueItem(InvoiceLineType::ClassSeat, $event->public_id, 'Seat at '.mb_substr($this->events->rulesOf($event)->title, 0, 150), $price);
    }

    /**
     * The materials of the event an ask names, at its fee.
     *
     * @param  QuoteAsk  $ask  The event's public id; an ask with an amount names nothing.
     */
    public function materials(QuoteAsk $ask): ?DueItem
    {
        $event = $this->offered($ask);
        $fee = $event === null ? null : $this->events->rulesOf($event)->materialsFee;

        return $event === null || $fee === null || $fee->amount <= 0 ? null : new DueItem(InvoiceLineType::MaterialsFee, $event->public_id, 'Materials for '.mb_substr($this->events->rulesOf($event)->title, 0, 150), $fee);
    }

    /**
     * The event an ask names, where people may register for it here now.
     *
     * @param  QuoteAsk  $ask  The ask.
     */
    private function offered(QuoteAsk $ask): ?Event
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $event = $this->events->find($ask->thingId);
        if ($event === null || $event->state() !== EventState::Published || $event->registration !== EventRegistration::Here) {
            return null;
        }

        return $this->events->isOver($this->events->meetingsOf([$event])[$event->id] ?? []) ? null : $event;
    }
}
