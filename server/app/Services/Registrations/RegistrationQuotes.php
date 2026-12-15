<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Sessions\SessionPriceFor;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Support\Ledger\DueItem;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Registrations\SeatCharge;

/**
 * A session's seat and its materials as things anyone may ask the price of (docs/design.md EVT-3, PAY-17),
 * the registrations part's two entries in {@see QuotableThings}: named by the session's id, each priced by
 * the one rule registering bills a seat by ({@see RegistrationChecks::seatCharge()}), for the person the
 * ask is for as registering prices them ({@see RegistrationChecks::priceFor()}), or at the member's price
 * where it is for nobody, so what a page shows before it registers is what is charged. Only
 * a session people register for here that is published, not canceled and not over is answered; a draft, a
 * private session and one with no such price are answered as nothing.
 */
final readonly class RegistrationQuotes
{
    /**
     * @param  SessionRepository  $sessions  The sessions.
     * @param  RegistrationChecks  $checks  Which price the person a seat is for pays.
     */
    public function __construct(private SessionRepository $sessions, private RegistrationChecks $checks) {}

    /**
     * A seat at the session an ask names, at the price the person it is for pays.
     *
     * @param  QuoteAsk  $ask  The session's public id; an ask with an amount names nothing.
     */
    public function seat(QuoteAsk $ask): ?DueItem
    {
        $session = $this->offered($ask);
        $charge = $session === null ? null : $this->charge($session, $ask);

        return $session === null || $charge?->seat === null ? null : $charge->seatItem($session->public_id, $this->title($session), $charge->seat, $ask->for?->public_id);
    }

    /**
     * The materials of the session an ask names, at its fee.
     *
     * @param  QuoteAsk  $ask  The session's public id; an ask with an amount names nothing.
     */
    public function materials(QuoteAsk $ask): ?DueItem
    {
        $session = $this->offered($ask);

        // The rule bills no fee of nothing.
        return $session === null ? null : $this->charge($session, $ask)?->materialsItem($session->public_id, $this->title($session), $ask->for?->public_id);
    }

    /**
     * What one seat of the level the ask names at a session bills the person it is for, by the rule
     * registering bills it by; the member's price where it is for nobody. The level is the one named, or the
     * session's one level where it offers one and none is named (EVT-43).
     *
     * @param  Session  $session  The session.
     * @param  QuoteAsk  $ask  The ask.
     * @return ?SeatCharge Null for a level that is not one the session offers, or none named where it offers several.
     */
    private function charge(Session $session, QuoteAsk $ask): ?SeatCharge
    {
        $rules = $this->sessions->rulesOf($session);
        $level = $ask->pricingLevelId === null ? ($rules->several() ? null : $rules->first()) : $rules->level($ask->pricingLevelId);

        return $level === null || $level->retired ? null : RegistrationChecks::seatCharge($rules, $level, $ask->for === null ? SessionPriceFor::Member : $this->checks->priceFor($ask->for));
    }

    /**
     * The session's title as a line's words give it, cut to the length a line's words take.
     *
     * @param  Session  $session  The session.
     */
    private function title(Session $session): string
    {
        return mb_substr($this->sessions->rulesOf($session)->title, 0, 150);
    }

    /**
     * The session an ask names, where people may register for it here now.
     *
     * @param  QuoteAsk  $ask  The ask.
     */
    private function offered(QuoteAsk $ask): ?Session
    {
        if ($ask->thingId === null || $ask->amount !== null) {
            return null;
        }
        $session = $this->sessions->find($ask->thingId);
        if ($session === null || $session->state() !== SessionState::Published || $this->sessions->registrationOf($session) !== SessionRegistration::Here) {
            return null;
        }

        return $this->sessions->isOver($session) ? null : $session;
    }
}
