<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Models\Sessions\Session;
use App\Support\Sessions\RegistrationTerms;
use App\Support\Sessions\SessionTermsSettings;

/**
 * The one reader of a session's terms for registering and canceling (docs/design.md EVT-3, EVT-7, EVT-8;
 * proposals N3 and N8 of the plan): the hours of its full refund, the cancellation fee after them and the hours
 * before it starts at which registration closes, as the session states them, or the settings' where it
 * states none; and the moment registration closes, worked out from those hours and its start, so a session
 * moved moves it with it. Those are the session's own terms, which a move changes nothing of. A registration whose seat was taken before the
 * session's last move after it was published gives back everything to a cancel until the session starts,
 * whatever its deadline; worked out from the two moments each time, and never stored (P6).
 */
final readonly class SessionTermsReader
{
    /**
     * @param  SettingsReader  $settings  The terms of a session that states none.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * A session's terms: its own, or those that hold for a registration whose seat was taken at a moment.
     *
     * @param  Session  $session  The session.
     * @param  ?\DateTimeImmutable  $seatTakenAt  When the registration's seat was taken; null for the session's own terms.
     */
    public function termsOf(Session $session, ?\DateTimeImmutable $seatTakenAt = null): RegistrationTerms
    {
        $hours = max(0, $session->cancel_hours_before ?? $this->settings->integer(SessionTermsSettings::CANCEL_HOURS_BEFORE));
        $fee = min(100, max(0, $session->cancellation_fee_percent ?? $this->settings->integer(SessionTermsSettings::CANCELLATION_FEE_PERCENT)));
        $start = $session->starts_at->toDateTimeImmutable();
        $closesHours = max(0, $session->registration_closes_hours_before ?? $this->settings->integer(SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE));
        $closesAt = $start->modify("-{$closesHours} hours");
        $movedAt = $session->moved_at?->toDateTimeImmutable();
        $movedSince = $seatTakenAt !== null && $movedAt !== null && $seatTakenAt < $movedAt;
        $fullUntil = $movedSince ? $start : $start->modify("-{$hours} hours");

        return new RegistrationTerms($closesAt, $fullUntil, $start, $hours, $fee, $movedSince, $closesHours);
    }
}
