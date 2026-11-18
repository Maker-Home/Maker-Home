<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Contracts\SettingsReader;
use App\Enums\Events\WaitlistMode;
use App\Models\Events\Event;
use App\Support\EventGround\WaitlistSettings;

/**
 * The one reader of the way an event's waiting list works (docs/design.md EVT-31): the way it states, or
 * the organization's default, read when asked, so an event that states none follows a change of it.
 */
final readonly class WaitlistModes
{
    /**
     * @param  SettingsReader  $settings  The organization's default.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * The way in force for an event.
     *
     * @param  Event  $event  The event.
     */
    public function of(Event $event): WaitlistMode
    {
        return $event->waitlist_mode ?? $this->default();
    }

    /**
     * The organization's default: the setting's way, or everyone told where it holds none known.
     */
    public function default(): WaitlistMode
    {
        return WaitlistMode::tryFrom($this->settings->text(WaitlistSettings::MODE)) ?? WaitlistMode::Everyone;
    }
}
