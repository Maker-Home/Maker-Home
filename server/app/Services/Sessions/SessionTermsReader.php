<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Models\Sessions\Session;
use App\Support\SessionReviews\SessionReviewSettings;
use App\Support\Sessions\RegistrationTerms;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\TermsInForce;

/**
 * The one reader of a session's terms for registering and canceling (EVT-3, EVT-7, EVT-8): the
 * seconds of its full refund, the cancellation fee after them and the seconds
 * before it starts at which registration closes, as the session states them, or the settings' where it
 * states none; and the moment registration closes, worked out from those seconds and its start, so a session
 * moved moves it with it. Those are the session's own terms, which a move changes nothing of. A registration whose seat was taken before the
 * session's last move after it was published gives back everything to a cancel until the session starts,
 * whatever its deadline; worked out from the two moments each time, and never stored (P6). It is also the one
 * place each term in force is worked out from what a session or a program states and the settings (EVT-7,
 * EVT-44, EVT-47): the seconds of changing a pricing level, whether the materials fee is kept, whether a class
 * asks for reviews, and the whole of the terms a session's, a program's and the organization's answers give.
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
        $seconds = $this->cancelSeconds($session->cancel_seconds_before);
        $fee = $this->cancellationFee($session->cancellation_fee_percent);
        $start = $session->starts_at->toDateTimeImmutable();
        $closesSeconds = $this->closesSeconds($session->registration_closes_seconds_before);
        $closesAt = $start->modify("-{$closesSeconds} seconds");
        $movedAt = $session->moved_at?->toDateTimeImmutable();
        $movedSince = $seatTakenAt !== null && $movedAt !== null && $seatTakenAt < $movedAt;
        $fullUntil = $movedSince ? $start : $start->modify("-{$seconds} seconds");

        return new RegistrationTerms($closesAt, $fullUntil, $start, $seconds, $fee, $movedSince, $closesSeconds);
    }

    /**
     * The terms in force of a record that states some of them: each as stated, or the setting's where it
     * states none.
     *
     * @param  ?int  $closesSeconds  The seconds before the start at which registration closes; null for the setting.
     * @param  bool  $changeAllowed  Whether the record allows a change of pricing level at all.
     * @param  ?int  $changeSeconds  The seconds before the start until which a person changes their pricing level; null for the setting.
     * @param  ?int  $cancelSeconds  The seconds of the full refund; null for the setting.
     * @param  ?int  $feePercent  The cancellation fee after them; null for the setting.
     * @param  ?bool  $keepsFee  Whether a cancel after the deadline keeps the materials fee; null for the setting.
     */
    public function inForce(?int $closesSeconds, bool $changeAllowed, ?int $changeSeconds, ?int $cancelSeconds, ?int $feePercent, ?bool $keepsFee): TermsInForce
    {
        return new TermsInForce($this->closesSeconds($closesSeconds), $this->pricingLevelChangeSeconds($changeAllowed, $changeSeconds), $this->cancelSeconds($cancelSeconds), $this->cancellationFee($feePercent), $this->keepsMaterialsFee($keepsFee));
    }

    /**
     * The organization's own terms: those of a record that states none.
     */
    public function organization(): TermsInForce
    {
        return $this->inForce(null, true, null, null, null, null);
    }

    /**
     * Until how many seconds before a session starts a person changes their pricing level (EVT-44): none where
     * the record allows no change, its own seconds where it states them, and otherwise the setting, which may
     * allow none.
     *
     * @param  bool  $allowed  Whether the record allows a change.
     * @param  ?int  $seconds  The seconds it states; null for the setting.
     * @return ?int The seconds; null where a person may not.
     */
    public function pricingLevelChangeSeconds(bool $allowed, ?int $seconds): ?int
    {
        if (! $allowed) {
            return null;
        }

        return $seconds ?? SessionTermsSettings::pricingLevelChangeSeconds($this->settings->integer(SessionTermsSettings::PRICING_LEVEL_CHANGE_SECONDS_BEFORE));
    }

    /**
     * Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7).
     *
     * @param  ?bool  $stated  What the program states; null for the setting.
     */
    public function keepsMaterialsFee(?bool $stated): bool
    {
        return $stated ?? $this->settings->boolean(SessionTermsSettings::KEEPS_MATERIALS_FEE);
    }

    /**
     * Whether a class asks the people checked in for a review once its attendance is handed in (EVT-47).
     *
     * @param  ?bool  $stated  What its program states; null for the setting.
     */
    public function reviewsAsked(?bool $stated): bool
    {
        return $stated ?? $this->settings->boolean(SessionReviewSettings::ASKED);
    }

    /**
     * The seconds before the start at which registration closes, never below none.
     *
     * @param  ?int  $stated  The seconds stated; null for the setting.
     */
    private function closesSeconds(?int $stated): int
    {
        return max(0, $stated ?? $this->settings->integer(SessionTermsSettings::REGISTRATION_CLOSES_SECONDS_BEFORE));
    }

    /**
     * The seconds of the full refund, never below none.
     *
     * @param  ?int  $stated  The seconds stated; null for the setting.
     */
    private function cancelSeconds(?int $stated): int
    {
        return max(0, $stated ?? $this->settings->integer(SessionTermsSettings::CANCEL_SECONDS_BEFORE));
    }

    /**
     * The cancellation fee, from 0 to 100 percent.
     *
     * @param  ?int  $stated  The fee stated; null for the setting.
     */
    private function cancellationFee(?int $stated): int
    {
        return min(100, max(0, $stated ?? $this->settings->integer(SessionTermsSettings::CANCELLATION_FEE_PERCENT)));
    }
}
