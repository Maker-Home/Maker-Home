<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Contracts\SettingsReader;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Support\EventGround\EventTermsSettings;
use App\Support\EventGround\RegistrationTerms;

/**
 * The one reader of an event's terms for registering and canceling (docs/design.md EVT-3, EVT-7, EVT-8;
 * proposals N3 and N8 of the plan): the hours of its full refund and the share after them, as the event
 * states them, or the settings' for an event made before events stated them; and the moment registration
 * closes, the one it states where that is before its first meeting starts, and the start otherwise. Those
 * are the event's own terms, which a move changes nothing of. A registration whose seat was taken before the
 * event's last move after it was published gives back everything to a cancel until the event starts,
 * whatever its deadline; worked out from the two moments each time, and never stored (P6).
 */
final readonly class EventTermsReader
{
    /**
     * @param  SettingsReader  $settings  The terms of an event that states none.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * An event's terms: its own, or those that hold for a registration whose seat was taken at a moment.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     * @param  ?\DateTimeImmutable  $seatTakenAt  When the registration's seat was taken; null for the event's own terms.
     */
    public function termsOf(Event $event, array $meetings, ?\DateTimeImmutable $seatTakenAt = null): RegistrationTerms
    {
        $hours = max(0, $event->cancel_hours_before ?? $this->settings->integer(EventTermsSettings::CANCEL_HOURS_BEFORE));
        $share = min(100, max(0, $event->refund_percent_after ?? $this->settings->integer(EventTermsSettings::REFUND_AFTER_DEADLINE)));
        $start = $meetings === [] ? null : $meetings[0]->starts_at->toDateTimeImmutable();
        $stated = $event->registration_closes_at?->toDateTimeImmutable();
        $closesAt = $start === null ? null : ($stated !== null && $stated < $start ? $stated : $start);
        $movedAt = $event->moved_at?->toDateTimeImmutable();
        $movedSince = $seatTakenAt !== null && $movedAt !== null && $seatTakenAt < $movedAt;
        $fullUntil = $movedSince ? $start : $start?->modify("-{$hours} hours");

        return new RegistrationTerms($closesAt, $fullUntil, $start, $hours, $share, $movedSince);
    }
}
