<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Contracts\SettingsReader;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Support\EventGround\EventTermsSettings;
use App\Support\EventGround\RegistrationTerms;

/**
 * The one reader of an event's terms for registering and canceling (docs/design.md EVT-3, EVT-7; proposal
 * N3 of the plan). No event states terms of its own yet, so every event closes registration when its first
 * meeting starts and is given the settings' terms; once an event states its own, they are read here, and
 * nothing that asks changes.
 */
final readonly class EventTermsReader
{
    /**
     * @param  SettingsReader  $settings  The terms every event is given.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * An event's terms.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings, the first first.
     */
    public function termsOf(Event $event, array $meetings): RegistrationTerms
    {
        $hours = max(0, $this->settings->integer(EventTermsSettings::CANCEL_HOURS_BEFORE));
        $share = min(100, max(0, $this->settings->integer(EventTermsSettings::REFUND_AFTER_DEADLINE)));
        $start = $meetings === [] ? null : $meetings[0]->starts_at->toDateTimeImmutable();

        return new RegistrationTerms($start, $start?->modify("-{$hours} hours"), $start, $hours, $share);
    }
}
