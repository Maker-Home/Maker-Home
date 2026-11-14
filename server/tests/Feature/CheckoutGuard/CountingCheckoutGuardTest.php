<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Enums\Integrations\PluginState;
use App\Jobs\CheckoutGuard\PurgeCheckoutAttemptCounts;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\CheckoutGuard\CountingCheckoutGuard;
use App\Services\Integrations\PluginAdministration;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\CheckoutGuard\TestChallengePlugin;

/**
 * The checkout guard (docs/design.md SEC-12, SEC-15, SEC-55, SEC-63, W-69): declines are counted across
 * every public form by each source, a challenge goes on every checkout at the first number and public
 * checkout pauses at the second, each with an alert that names no value, and an honest caller is kept
 * out only by the pause, never a signed-in member paying their own invoice.
 */
final class CountingCheckoutGuardTest extends CheckoutGuardTestCase
{
    public function test_the_application_binds_the_counting_guard_in_place_of_the_default_that_pauses(): void
    {
        $this->assertInstanceOf(CountingCheckoutGuard::class, $this->guard());
        $this->assertTrue($this->guard()->mayStart($this->checkoutAttempt($this->ownEmail()), null));
    }

    public function test_declines_from_rotating_addresses_on_one_email_still_put_a_challenge_on_every_checkout(): void
    {
        $email = $this->ownEmail();
        $this->decline(4, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($email));
        $this->assertTrue($this->guard()->mayStart($this->checkoutAttempt($this->ownEmail()), null), 'Four declines are under the first number.');
        $this->assertSame([], $this->alerts->posted);

        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(strtoupper($email)));

        $refused = $this->guard()->mayStart($this->checkoutAttempt($this->ownEmail()), null);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChallengeNeeded, $refused->code);
        $this->assertCount(1, $this->alerts->posted);
        $text = $this->alerts->posted[0]['text'];
        $this->assertStringContainsString('5 declines in 60 minutes from one email address', $text);
        $this->assertStringNotContainsString('example.org', $text);
        $this->assertStringNotContainsString('198.18.', $text);
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_key', 'like', '%example.org%')->count(), 'An email address is counted only by its fingerprint.');
    }

    public function test_declines_on_one_payment_method_from_new_addresses_and_emails_trip_the_count_by_its_fingerprint(): void
    {
        $card = 'card-'.$this->ids->next()->value;
        $this->decline(5, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail()), static fn (int $i): string => $card);

        $this->assertInstanceOf(Refusal::class, $this->guard()->mayStart($this->checkoutAttempt(), null));
        $this->assertStringContainsString('from one payment method', $this->alerts->posted[0]['text']);
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_key', $card)->count(), 'A method is counted only by a fingerprint of its fingerprint.');
    }

    public function test_paid_checkouts_are_counted_and_never_ask_a_challenge(): void
    {
        $email = $this->ownEmail();
        for ($i = 0; $i < 8; $i++) {
            $this->guard()->noteOutcome($this->checkoutAttempt($email), null, true);
        }

        $this->assertTrue($this->guard()->mayStart($this->checkoutAttempt(), null));
        $this->assertSame(8, (int) DB::table('checkout_attempt_counts')->where('source_kind', 'emailAddress')->where('minute_start', '>=', now()->startOfMinute())->sum('attempts'));
    }

    public function test_a_decline_noted_inside_a_transaction_that_rolls_back_is_still_counted_once(): void
    {
        $address = $this->ownAddress();
        $guard = $this->guard();

        DB::beginTransaction();
        DB::transaction(static fn (): null => $guard->noteOutcome(new CheckoutAttempt($address), null, false));
        $this->assertSame(0, $this->declinesOf($address), 'Nothing is written while a transaction is open.');
        DB::rollBack();
        $this->assertSame(1, $this->declinesOf($address));

        DB::transaction(static fn (): null => $guard->noteOutcome(new CheckoutAttempt($address), null, false));
        $this->assertSame(2, $this->declinesOf($address), 'A committed one is counted once too.');
    }

    public function test_a_challenge_is_asked_before_the_pause_and_the_pause_holds_until_an_admin_resumes_it(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 4);
        $address = $this->ownAddress();
        $tester = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail(), $address);
        $honest = $this->checkoutAttempt($this->ownEmail());
        $conditions = $this->app->make(CheckoutConditions::class);

        $this->decline(2, $tester);
        $this->assertSame(CheckoutGuardState::Challenged, $conditions->now()->state);
        $this->decline(1, $tester);
        $this->assertSame(CheckoutGuardState::Challenged, $conditions->now()->state, 'The pause comes only past the second number.');
        $this->decline(1, $tester);

        $condition = $conditions->now();
        $this->assertSame(CheckoutGuardState::Paused, $condition->state);
        $this->assertInstanceOf(CheckoutPause::class, $condition->pause);
        $this->assertSame(CheckoutGuardPauseCause::Declines, $condition->pause->cause);
        $this->assertSame('4 declines in 60 minutes from one address.', $condition->pause->reason);
        $entry = DB::table('audit_entries')->where('record_kind', 'checkoutPause')->where('record_public_id', $condition->pause->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('system', $entry->actor_kind);
        $this->assertCount(2, $this->alerts->posted);
        $this->assertStringContainsString('Public checkout has paused itself', $this->alerts->posted[1]['text']);
        $refused = $this->guard()->mayStart($honest, null);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::CheckoutPaused, $refused->code);

        $this->travel(2)->minutes();
        $this->assertSame(CheckoutGuardState::Paused, $conditions->now()->state, 'It does not lift by itself.');
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->assertSame(CheckoutGuardState::Challenged, $conditions->now()->state, 'Resumed, the declines in the window still ask a challenge.');

        $this->travel(1)->minutes();
        $this->decline(3, $tester);
        $this->assertSame(CheckoutGuardState::Challenged, $conditions->now()->state, 'Declines before the resume do not count toward a new pause.');
        $this->decline(1, $tester);
        $this->assertSame(CheckoutGuardState::Paused, $conditions->now()->state);
    }

    public function test_two_declines_reaching_the_second_number_make_one_pause(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 2);
        $email = $this->ownEmail();

        $this->decline(4, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($email));

        $this->assertSame(1, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
        $this->assertCount(1, array_filter($this->alerts->posted, static fn (array $alert): bool => str_contains($alert['text'], 'paused itself')));
    }

    public function test_a_pause_number_at_or_below_the_challenge_number_still_asks_a_challenge_first(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 3);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 2);
        $address = $this->ownAddress();
        $conditions = $this->app->make(CheckoutConditions::class);

        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->assertSame(CheckoutGuardState::Challenged, $conditions->now()->state);
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->assertSame(CheckoutGuardState::Paused, $conditions->now()->state);
    }

    public function test_an_honest_caller_is_never_locked_out_by_anothers_declines_except_by_the_pause(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $address = $this->ownAddress();
        $honest = $this->checkoutAttempt($this->ownEmail());
        $member = new CheckoutAttempt($this->ownAddress(), payerPersonId: $this->ids->next()->value);
        $this->decline(2, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));

        $challenge = $this->challenge();
        $this->assertTrue($this->guard()->mayStart($honest, $this->passingAnswer($challenge)), 'An honest caller pays with one more step.');
        $this->assertTrue($this->guard()->mayStart($member, null), 'A signed-in payer of their own invoice is on no public form, and is asked nothing.');

        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->guard()->mayStart($honest, $this->passingAnswer($challenge))), 'The pause is the one brake that keeps an honest caller out.');
        $this->assertTrue($this->guard()->mayStart($member, null), 'A signed-in payer paying their own invoice is not paused.');

        TestChallengePlugin::$refusing = true;
        $this->assertTrue($this->guard()->mayStart($member, null), 'Nor kept out where no challenge can be had.');
        $this->guard()->noteOutcome($member, null, false);
        $this->assertSame(1, (int) DB::table('checkout_attempt_counts')->where('source_kind', 'address')->where('source_key', $member->address)->sum('declines'), 'Their outcomes are counted as any other.');
    }

    public function test_a_wrong_or_malformed_answer_is_asked_again(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 1);
        $address = $this->ownAddress();
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $challenge = $this->challenge();

        foreach ([$challenge.'.wrong', 'no-full-stop', '.response', $challenge.'.', '!!.response'] as $answer) {
            $refused = $this->guard()->mayStart($this->checkoutAttempt(), $answer);
            $this->assertInstanceOf(Refusal::class, $refused, $answer);
            $this->assertSame(RefusalCode::ChallengeNeeded, $refused->code, $answer);
            $this->assertSame(['challengeAnswer'], array_keys($refused->fields));
        }
    }

    public function test_with_no_challenge_to_be_had_a_challenged_checkout_is_paused_for_the_public(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 1);
        $address = $this->ownAddress();
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $challenge = $this->challenge();

        TestChallengePlugin::$refusing = true;
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->guard()->mayStart($this->checkoutAttempt(), $this->passingAnswer($challenge))), 'An answer that cannot be judged does not pass.');
        TestChallengePlugin::$refusing = false;
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_PLUGIN, $this->ids->next()->value);
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->guard()->mayStart($this->checkoutAttempt(), null)), 'A challenge that cannot be shown does not open checkout.');
    }

    public function test_the_challenge_plugin_the_setting_names_is_not_wound_down_under_it(): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->asAdmin(fn (): InstalledPlugin|Refusal => $administration->changeState($this->challengePlugin, PluginState::Off));

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::StillDependedOn, $changed->code);
        $this->assertStringContainsString(CheckoutGuardSettings::CHALLENGE_PLUGIN, $changed->message.$changed->devMessage);
    }

    public function test_the_purge_removes_counts_older_than_the_window_and_a_day(): void
    {
        $address = $this->ownAddress();
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->travel(24)->hours();
        $this->app->call([new PurgeCheckoutAttemptCounts, 'handle']);
        $this->assertSame(1, DB::table('checkout_attempt_counts')->where('source_key', $address)->count(), 'A day on, it is still kept.');

        $this->travel(2)->hours();
        $this->app->call([new PurgeCheckoutAttemptCounts, 'handle']);
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_key', $address)->count());
    }

    /**
     * A challenge's id, as the guard gives it to a caller now.
     */
    private function challenge(): string
    {
        $id = $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->json('challenge.challengeId');
        $this->assertIsString($id, 'A challenge is shown.');

        return $id;
    }

    /**
     * The declines counted against an address in the window now.
     *
     * @param  string  $address  The address.
     */
    private function declinesOf(string $address): int
    {
        return (int) DB::table('checkout_attempt_counts')->where('source_kind', 'address')->where('source_key', $address)->sum('declines');
    }

    /**
     * The code of a refusal, failing where the answer is none.
     *
     * @param  true|Refusal  $answer  The guard's answer.
     */
    private function refusalOf(true|Refusal $answer): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->code;
    }
}
