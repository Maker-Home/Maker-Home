<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\CheckoutAlert;
use App\ApiClient\CheckoutGuardPauseCause;
use App\ApiClient\CheckoutGuardSource;
use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutGuardThreshold;
use App\ApiClient\CheckoutState;
use App\Enums\Tone;

/**
 * The words the public checkout page writes for what the checkout guard's operations answer
 * (docs/design.md SEC-12, SEC-15, SEC-29): how public checkout stands and why, what each alert counted
 * and which of the guard's numbers it reached. A value of a list this client does not know is written by
 * {@see Words::of()}, never as the value.
 */
final readonly class CheckoutGuardWords
{
    /**
     * How public checkout stands, as the page's Status shows it.
     *
     * @param  CheckoutGuardState|string  $state  The state, or a value the client does not know.
     */
    public static function state(CheckoutGuardState|string $state): string
    {
        return match ($state) {
            CheckoutGuardState::Open => 'Open',
            CheckoutGuardState::Challenged => 'Challenge',
            CheckoutGuardState::Paused => 'Paused',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a state's status: green for open, amber for a challenge, red for paused.
     *
     * @param  CheckoutGuardState|string  $state  The state, or a value the client does not know.
     */
    public static function stateTone(CheckoutGuardState|string $state): Tone
    {
        return match ($state) {
            CheckoutGuardState::Open => Tone::Success,
            CheckoutGuardState::Challenged => Tone::Warning,
            CheckoutGuardState::Paused => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * Why public checkout stands as it does, in one sentence: what made the pause that holds, or what
     * the state means where no pause holds.
     *
     * @param  CheckoutState  $state  How public checkout stands, as `readCheckoutState` answers it.
     */
    public static function why(CheckoutState $state): string
    {
        if ($state->pauseCause !== null) {
            return match ($state->pauseCause) {
                CheckoutGuardPauseCause::ByHand => 'An admin paused it.',
                CheckoutGuardPauseCause::Declines => 'Too many payments were declined, so it paused by itself.',
                CheckoutGuardPauseCause::NoChallenge => 'Too many payments were declined and no challenge could be shown, so it paused by itself.',
                default => Words::of($state->pauseCause).'.',
            };
        }

        return match ($state->state) {
            CheckoutGuardState::Open => 'Payments on the public pages are taken as usual.',
            CheckoutGuardState::Challenged => 'Too many payments were declined, so every payment on the public pages asks a challenge first.',
            CheckoutGuardState::Paused => 'A challenge is needed and none can be shown just now.',
            default => Words::of($state->state).'.',
        };
    }

    /**
     * What an alert counted, as the alerts' column "Source" shows it.
     *
     * @param  CheckoutGuardSource|string  $source  The source, or a value the client does not know.
     */
    public static function source(CheckoutGuardSource|string $source): string
    {
        return match ($source) {
            CheckoutGuardSource::Address => 'IP address',
            CheckoutGuardSource::EmailAddress => 'Email address',
            CheckoutGuardSource::PaymentMethod => 'Payment method',
            CheckoutGuardSource::Link => 'Payment link',
            CheckoutGuardSource::Event => 'Event',
            CheckoutGuardSource::Payer => 'Signed-in payer',
            CheckoutGuardSource::AllTogether => 'All public forms',
            default => Words::of($source),
        };
    }

    /**
     * Which of the guard's numbers an alert reached, as the alerts' column "Limit" shows it.
     *
     * @param  CheckoutGuardThreshold|string  $threshold  The number, or a value the client does not know.
     */
    public static function threshold(CheckoutGuardThreshold|string $threshold): string
    {
        return match ($threshold) {
            CheckoutGuardThreshold::OwnNumber => 'Its own limit',
            CheckoutGuardThreshold::ChallengeNumber => 'Challenge limit',
            CheckoutGuardThreshold::PauseNumber => 'Pause limit',
            default => Words::of($threshold),
        };
    }

    /**
     * Whether an alert's source is kept only as a fingerprint, so the page names no value for it.
     *
     * @param  CheckoutAlert  $alert  The alert.
     */
    public static function fingerprintOnly(CheckoutAlert $alert): bool
    {
        return $alert->source === CheckoutGuardSource::EmailAddress || $alert->source === CheckoutGuardSource::PaymentMethod;
    }
}
