<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\WaitlistMode;
use App\Models\Sessions\Session;
use App\Support\Sessions\WaitlistSettings;

/**
 * The one reader of the way a session's waiting list works (docs/design.md EVT-31): the way it states, or
 * the organization's default, read when asked, so a session that states none follows a change of it.
 */
final readonly class WaitlistModes
{
    /**
     * @param  SettingsReader  $settings  The organization's default.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * The way in force for a session.
     *
     * @param  Session  $session  The session.
     */
    public function of(Session $session): WaitlistMode
    {
        return $session->waitlist_mode ?? $this->default();
    }

    /**
     * The organization's default: the setting's way, or everyone told where it holds none known.
     */
    public function default(): WaitlistMode
    {
        return WaitlistMode::tryFrom($this->settings->text(WaitlistSettings::MODE)) ?? WaitlistMode::Everyone;
    }
}
