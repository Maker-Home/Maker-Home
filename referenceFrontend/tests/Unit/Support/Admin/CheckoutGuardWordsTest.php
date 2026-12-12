<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\CheckoutAlert;
use App\ApiClient\CheckoutGuardPauseCause;
use App\ApiClient\CheckoutGuardSource;
use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutGuardThreshold;
use App\ApiClient\CheckoutState;
use App\Enums\Tone;
use App\Support\Admin\CheckoutGuardWords;
use PHPUnit\Framework\TestCase;

/**
 * The public checkout page's words: every state, cause, source and number in plain words, a value this
 * client does not know included, why checkout stands as it does with a pause and without one, and which
 * sources are kept only as fingerprints.
 */
final class CheckoutGuardWordsTest extends TestCase
{
    public function test_every_value_has_words_and_no_code_value_is_shown(): void
    {
        foreach (CheckoutGuardState::cases() as $state) {
            $this->assertNotSame($state->value, CheckoutGuardWords::state($state));
            $this->assertNotSame(Tone::Neutral, CheckoutGuardWords::stateTone($state));
        }
        foreach (CheckoutGuardSource::cases() as $source) {
            $this->assertNotSame($source->value, CheckoutGuardWords::source($source));
        }
        foreach (CheckoutGuardThreshold::cases() as $reached) {
            $this->assertNotSame($reached->value, CheckoutGuardWords::threshold($reached));
        }
        $this->assertSame('Challenge', CheckoutGuardWords::state(CheckoutGuardState::Challenged));
        $this->assertSame('All public forms', CheckoutGuardWords::source(CheckoutGuardSource::AllTogether));
        $this->assertSame('Pause limit', CheckoutGuardWords::threshold(CheckoutGuardThreshold::PauseNumber));
        $this->assertSame('Held back', CheckoutGuardWords::state('heldBack'));
        $this->assertSame(Tone::Neutral, CheckoutGuardWords::stateTone('heldBack'));
        $this->assertSame('Phone number', CheckoutGuardWords::source('phoneNumber'));
        $this->assertSame('Night number', CheckoutGuardWords::threshold('nightNumber'));
    }

    public function test_why_names_the_cause_of_a_pause_and_otherwise_what_the_state_means(): void
    {
        $at = new \DateTimeImmutable('@0');
        foreach (CheckoutGuardPauseCause::cases() as $cause) {
            $this->assertStringEndsWith('.', CheckoutGuardWords::why(new CheckoutState('"r02d3b1f497cc913d80db04179b08c130"', CheckoutGuardState::Paused, null, $at, $cause)));
        }
        $this->assertSame('An admin paused it.', CheckoutGuardWords::why(new CheckoutState('"r02d3b1f497cc913d80db04179b08c130"', CheckoutGuardState::Paused, null, $at, CheckoutGuardPauseCause::ByHand)));
        $this->assertStringContainsString('no challenge could be shown', CheckoutGuardWords::why(new CheckoutState('"r02d3b1f497cc913d80db04179b08c130"', CheckoutGuardState::Paused, null, $at, CheckoutGuardPauseCause::NoChallenge)));
        $this->assertSame('Held by rules.', CheckoutGuardWords::why(new CheckoutState('"r02d3b1f497cc913d80db04179b08c130"', CheckoutGuardState::Paused, null, $at, 'heldByRules')));
        $this->assertSame('Payments on the public pages are taken as usual.', CheckoutGuardWords::why(new CheckoutState('"rfc93e080eea8d52c7cfa2d7d79c66602"', CheckoutGuardState::Open, null, null, null)));
        $this->assertStringContainsString('asks a challenge first', CheckoutGuardWords::why(new CheckoutState('"r94383180e52ca7dc368c31cb6814de3d"', CheckoutGuardState::Challenged, null, null, null)));
        $this->assertSame('A challenge is needed and none can be shown just now.', CheckoutGuardWords::why(new CheckoutState('"r02d3b1f497cc913d80db04179b08c130"', CheckoutGuardState::Paused, null, null, null)));
    }

    public function test_only_an_email_address_and_a_payment_method_are_kept_as_fingerprints_alone(): void
    {
        $fingerprints = array_values(array_filter(CheckoutGuardSource::cases(), static fn (CheckoutGuardSource $source): bool => CheckoutGuardWords::fingerprintOnly(self::alert($source))));

        $this->assertSame([CheckoutGuardSource::EmailAddress, CheckoutGuardSource::PaymentMethod], $fingerprints);
    }

    /**
     * An alert counted by one source.
     *
     * @param  CheckoutGuardSource  $source  What was counted.
     */
    private static function alert(CheckoutGuardSource $source): CheckoutAlert
    {
        $at = new \DateTimeImmutable('@0');

        return new CheckoutAlert('"r1098884cfe16d47b984f895a7e8b4d88"', $source, null, null, 0, 1, 1, CheckoutGuardThreshold::OwnNumber, $at, $at);
    }
}
