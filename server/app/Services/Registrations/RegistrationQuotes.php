<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Models\Events\Event;
use App\Services\Events\EventRepository;
use App\Support\Ledger\DueItem;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Registrations\SeatCharge;

/**
 * An event's seat and its materials as things anyone may ask the price of (docs/design.md EVT-3, PAY-17),
 * the registrations part's two entries in {@see QuotableThings}: named by the event's id, each priced by
 * the one rule registering bills a seat by ({@see RegistrationChecks::seatCharge()}), for the person the
 * ask is for as registering prices them ({@see RegistrationChecks::priceFor()}), or at the member's price
 * where it is for nobody, so what a page shows before it registers is what is charged. Only
 * an event people register for here that is published, not canceled and not over is answered; a draft, a
 * private event and one with no such price are answered as nothing.
 */
final readonly class RegistrationQuotes
{
    /**
     * @param  EventRepository  $events  The events.
     * @param  RegistrationChecks  $checks  Which price the person a seat is for pays.
     */
    public function __construct(private EventRepository $events, private RegistrationChecks $checks) {}

    /**
     * A seat at the event an ask names, at the price the person it is for pays.
     *
     * @param  QuoteAsk  $ask  The event's public id; an ask with an amount names nothing.
     */
    public function seat(QuoteAsk $ask): ?DueItem
    {
        $event = $this->offered($ask);
        $charge = $event === null ? null : $this->charge($event, $ask);

        return $event === null || $charge?->seat === null ? null : $charge->seatItem($event->public_id, $this->title($event), $charge->seat, $ask->for?->public_id);
    }

    /**
     * The materials of the event an ask names, at its fee.
     *
     * @param  QuoteAsk  $ask  The event's public id; an ask with an amount names nothing.
     */
    public function materials(QuoteAsk $ask): ?DueItem
    {
        $event = $this->offered($ask);

        // The rule bills no fee of nothing.
        return $event === null ? null : $this->charge($event, $ask)?->materialsItem($event->public_id, $this->title($event), $ask->for?->public_id);
    }

    /**
     * What one seat of the level the ask names at an event bills the person it is for, by the rule
     * registering bills it by; the member's price where it is for nobody. The level is the one named, or the
     * event's one level where it offers one and none is named (EVT-43).
     *
     * @param  Event  $event  The event.
     * @param  QuoteAsk  $ask  The ask.
     * @return ?SeatCharge Null for a level that is not one the event offers, or none named where it offers several.
     */
    private function charge(Event $event, QuoteAsk $ask): ?SeatCharge
    {
        $rules = $this->events->rulesOf($event);
        $level = $ask->pricingLevelId === null ? ($rules->several() ? null : $rules->first()) : $rules->level($ask->pricingLevelId);

        return $level === null || $level->retired ? null : RegistrationChecks::seatCharge($rules, $level, $ask->for === null ? EventPriceFor::Member : $this->checks->priceFor($ask->for));
    }

    /**
     * The event's title as a line's words give it, cut to the length a line's words take.
     *
     * @param  Event  $event  The event.
     */
    private function title(Event $event): string
    {
        return mb_substr($this->events->rulesOf($event)->title, 0, 150);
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
