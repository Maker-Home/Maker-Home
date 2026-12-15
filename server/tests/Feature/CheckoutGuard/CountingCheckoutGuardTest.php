<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Enums\Integrations\ChallengeForm;
use App\Enums\Integrations\PluginState;
use App\Enums\RateLimits\SecurityEventType;
use App\Jobs\CheckoutGuard\PurgeCheckoutAttemptCounts;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Services\Challenges\Challenges;
use App\Services\CheckoutGuard\CheckoutAttemptCounts;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\CheckoutGuard\CountingCheckoutGuard;
use App\Services\Integrations\PluginAdministration;
use App\Support\Challenges\ChallengeSettings;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\CheckoutGuard\TestChallengePlugin;
use Tests\Support\Integrations\StoppedClock;

/**
 * The checkout guard (docs/design.md SEC-12, SEC-15, SEC-55, SEC-63, W-69): one source's own count holds
 * that source alone, a signed-in payer included, and only the count of every public form together puts
 * the pause on everybody, with one alert that names no value; while a challenge plugin is on, a caller
 * who is nobody answers the challenge before every checkout. Each case is worked by hand from the numbers
 * it sets, beside an honest payer who must not pay for it.
 */
final class CountingCheckoutGuardTest extends CheckoutGuardTestCase
{
    public function test_the_application_binds_the_counting_guard_in_place_of_the_default_that_pauses(): void
    {
        $this->assertInstanceOf(CountingCheckoutGuard::class, $this->guard());
        $this->assertTrue($this->start($this->checkoutAttempt($this->ownEmail())));
    }

    public function test_while_a_challenge_plugin_is_on_a_caller_who_is_nobody_answers_it_from_the_first_checkout_and_somebody_never_does(): void
    {
        $refused = $this->guard()->checkStart($this->checkoutAttempt($this->ownEmail()), null);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChallengeNeeded, $refused->code, 'With no decline counted, the first checkout asks it.');
        $this->assertSame(['challengeAnswer'], array_keys($refused->fields));
        $this->assertTrue($this->guard()->checkStart($this->checkoutAttempt($this->ownEmail()), $this->passingAnswer($this->challenge())));
        $this->assertTrue($this->guard()->checkStart($this->checkoutAttempt($this->ownEmail())->withCaller(true), null), 'A caller who is somebody is never asked.');
        $this->assertTrue($this->guard()->checkStart($this->payerAttempt($this->ids->next()), null), 'A signed-in payer is never asked.');
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state);
        $this->assertSame([], $this->alerts->posted, 'Asking it is no change of checkout\'s and posts nothing.');

        $this->settings->set(ChallengeSettings::PLUGIN, $this->ids->next()->value);

        $this->assertTrue($this->guard()->checkStart($this->checkoutAttempt($this->ownEmail()), null), 'With no challenge plugin on, a checkout starts with nothing asked.');
        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('challenge', null);
    }

    public function test_a_tester_at_one_address_is_refused_at_the_number_for_one_source_and_an_honest_payer_beside_them_is_not(): void
    {
        // The defaults: 5 declines for one source, 30 of every public form for the pause.
        $address = $this->ownAddress();
        $honest = $this->checkoutAttempt($this->ownEmail());
        $this->decline(4, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->assertTrue($this->start(new CheckoutAttempt($address)), 'Four declines are under the number for one source.');

        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start(new CheckoutAttempt($address))));
        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start(new CheckoutAttempt($address, $this->ownEmail()))), 'A new email typed from the address is still the address.');
        $this->assertTrue($this->start($honest), 'Nobody else is touched.');
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state, 'Five of every public form is under the pause\'s number.');
        $this->assertSame([], $this->alerts->posted, 'A source held at its own number posts nothing.');
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $address));
        $this->assertCount(1, array_filter($this->log->messages('warning'), static fn (string $message): bool => $message === 'A checkout source reached its own number of declines'), 'It is logged once in the window.');

        $this->travel(59)->minutes();
        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start(new CheckoutAttempt($address))), 'Held until the window passes.');
        $this->travel(1)->minutes();
        $this->assertTrue($this->start(new CheckoutAttempt($address)));
    }

    public function test_a_tester_typing_one_email_from_rotating_addresses_is_refused_by_that_email_alone(): void
    {
        $email = $this->ownEmail();
        $this->decline(4, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($email));
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(strtoupper($email)));

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start($this->checkoutAttempt($email))));
        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start($this->checkoutAttempt(strtoupper($email)))));
        $this->assertTrue($this->start($this->checkoutAttempt($this->ownEmail())));
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_key', 'like', '%example.org%')->count(), 'An email address is counted only by its fingerprint.');
    }

    public function test_declines_through_one_link_refuse_that_link_alone(): void
    {
        $linkId = $this->ids->next()->value;
        $this->decline(5, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail(), null, null, $linkId));

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start($this->checkoutAttempt($this->ownEmail(), null, null, $linkId))));
        $this->assertTrue($this->start($this->checkoutAttempt($this->ownEmail(), null, null, $this->ids->next()->value)));
        $this->assertTrue($this->start($this->checkoutAttempt($this->ownEmail())));
    }

    public function test_two_addresses_in_one_ipv6_64_are_one_source(): void
    {
        $prefix = $this->ownIpv6Prefix();
        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $prefix.':1'));
        $this->decline(2, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $prefix.'ffff:ffff:ffff:ffff'));

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start(new CheckoutAttempt($prefix.':abcd'))));
        $this->assertTrue($this->start(new CheckoutAttempt($this->ownIpv6Prefix().':1')));
    }

    public function test_a_tester_spreading_declines_over_many_sources_puts_the_pause_on_everybody(): void
    {
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());
        $card = fn (int $i): string => 'card-'.$this->ids->next()->value;
        $honest = $this->checkoutAttempt($this->ownEmail());
        $payer = $this->payerAttempt($this->ids->next());

        $this->decline(29, $spread, $card);
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state, 'Twenty-nine of every public form is under the pause\'s number, and no source has two.');
        $this->assertSame([], $this->alerts->posted);
        $this->assertTrue($this->start($honest), 'An honest payer pays with the check alone.');

        $this->decline(1, $spread, $card);

        $condition = $this->conditions()->now();
        $this->assertSame(CheckoutGuardState::Paused, $condition->state);
        $this->assertInstanceOf(CheckoutPause::class, $condition->pause);
        $this->assertSame(CheckoutGuardPauseCause::Declines, $condition->pause->cause);
        $this->assertSame('30 declines in 60 minutes across every public form.', $condition->pause->reason);
        $entry = DB::table('audit_entries')->where('record_type', 'checkoutPause')->where('record_public_id', $condition->pause->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('system', $entry->actor_type);
        $this->assertCount(1, $this->alerts->posted, 'One alert for the pause, and none for any source.');
        $text = $this->alerts->posted[0]['text'];
        $this->assertStringContainsString('Public checkout has paused itself', $text);
        $this->assertStringNotContainsString('example.org', $text);
        $this->assertStringNotContainsString('198.18.', $text);
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->start($honest)));
        $this->assertTrue($this->guard()->checkStart($payer, null), 'A signed-in payer paying their own invoice is not paused.');
    }

    public function test_the_pause_holds_until_an_admin_resumes_it_and_declines_before_the_resume_do_not_count_toward_a_new_one(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 4);
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());

        $this->decline(3, $spread);
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state, 'The pause comes only at its own number.');
        $this->decline(1, $spread);
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);
        $this->assertSame('4 declines in 60 minutes across every public form.', $this->conditions()->now()->pause?->reason);

        $this->travel(2)->minutes();
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state, 'It does not lift by itself.');
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state);

        $this->travel(1)->minutes();
        $this->decline(3, $spread);
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state, 'Declines before the resume do not count toward a new pause.');
        $this->decline(1, $spread);
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);
    }

    public function test_declines_in_the_minute_of_a_resume_count_toward_the_next_pause(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());
        $this->decline(3, $spread);
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);

        $this->travelTo(CarbonImmutable::now()->utc()->startOfMinute()->addMinutes(2)->addSeconds(5));
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->travel(20)->seconds();
        $this->decline(3, $spread);

        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state, 'Three declines in the minute of the resume, after it, pause again.');
    }

    public function test_a_signed_in_payer_is_held_by_their_own_count_alone_and_never_challenged_or_paused(): void
    {
        // The defaults: 5 declines for one source.
        $payerId = $this->ids->next();
        $otherPayer = $this->payerAttempt($this->ids->next());
        $honest = $this->checkoutAttempt($this->ownEmail());
        $addresses = [];
        $declines = function (int $count) use ($payerId, &$addresses): void {
            $this->decline($count, function (int $i) use ($payerId, &$addresses): CheckoutAttempt {
                $addresses[] = $address = $this->ownAddress();

                return $this->payerAttempt($payerId, $address);
            }, fn (int $i): string => 'card-'.$this->ids->next()->value);
        };
        $declines(4);
        $this->assertTrue($this->start($this->payerAttempt($payerId)));

        $declines(1);

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start($this->payerAttempt($payerId))), 'Rotating addresses and cards does not help them.');
        $this->assertTrue($this->start($otherPayer));
        $this->assertTrue($this->start($honest));
        $this->assertSame(0, $this->conditions()->allDeclines($this->conditions()->windowStart(CarbonImmutable::now())), 'A payer\'s declines are on no public form.');
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_type', 'address')->whereIn('source_key', $addresses)->count(), 'Nor are they counted against the addresses they came from.');

        $this->asAdmin(fn (): mixed => $this->app->make(CheckoutPauses::class)->pauseByHand('Testing.'));
        $this->assertTrue($this->start($otherPayer), 'A pause holds no payer.');
        $this->assertSame(RefusalCode::CheckoutPaused, $this->refusalOf($this->start($honest)));
    }

    public function test_starts_are_counted_so_one_source_is_held_to_its_number_before_any_outcome(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_STARTS, 3);
        $address = $this->ownAddress();
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->start(new CheckoutAttempt($address, $this->ownEmail())));
        }

        $this->assertSame(RefusalCode::OverLimit, $this->refusalOf($this->start(new CheckoutAttempt($address, $this->ownEmail()))), 'Three in flight hold the address with no outcome known.');
        $this->assertTrue($this->start($this->checkoutAttempt($this->ownEmail())));
        $this->assertSame(3, $this->startsOf($address), 'A refused start is not counted.');

        $inTransaction = $this->ownAddress();
        DB::beginTransaction();
        $this->assertTrue($this->start(new CheckoutAttempt($inTransaction)));
        $this->assertSame(0, $this->startsOf($inTransaction), 'Nothing is written while a transaction is open.');
        DB::rollBack();
        $this->assertSame(1, $this->startsOf($inTransaction), 'A start asked in a call that rolled back still counts.');
    }

    public function test_an_outcome_noted_again_for_the_same_attempt_is_counted_once(): void
    {
        $address = $this->ownAddress();
        $attemptId = $this->ids->next()->value;
        $allBefore = $this->allDeclinesNow();

        $this->guard()->recordResult($attemptId, new CheckoutAttempt($address), null, false);
        $this->guard()->recordResult($attemptId, new CheckoutAttempt($address), null, false);

        $this->assertSame(1, $this->declinesOf($address));
        $this->assertSame($allBefore + 1, $this->allDeclinesNow());

        $retried = $this->ids->next()->value;
        $guard = $this->guard();
        DB::beginTransaction();
        DB::transaction(static fn (): null => $guard->recordResult($retried, new CheckoutAttempt($address), null, false));
        DB::rollBack();
        DB::transaction(static fn (): null => $guard->recordResult($retried, new CheckoutAttempt($address), null, false));
        $this->assertSame(2, $this->declinesOf($address), 'A job that rolled back and is tried again counts its decline once.');

        $this->expectException(\InvalidArgumentException::class);
        $guard->recordResult(' ', new CheckoutAttempt($address), null, false);
    }

    public function test_a_decline_noted_inside_a_transaction_that_rolls_back_is_still_counted_once(): void
    {
        $address = $this->ownAddress();
        $guard = $this->guard();

        DB::beginTransaction();
        DB::transaction(fn (): null => $guard->recordResult($this->ids->next()->value, new CheckoutAttempt($address), null, false));
        $this->assertSame(0, $this->declinesOf($address), 'Nothing is written while a transaction is open.');
        DB::rollBack();
        $this->assertSame(1, $this->declinesOf($address));

        DB::transaction(fn (): null => $guard->recordResult($this->ids->next()->value, new CheckoutAttempt($address), null, false));
        $this->assertSame(2, $this->declinesOf($address), 'A committed one is counted once too.');
    }

    public function test_many_sources_at_their_own_number_post_no_alert_and_the_pause_posts_one(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 5);
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());

        $this->decline(4, $spread);
        $this->assertSame([], $this->alerts->posted, 'Eight sources at their own number post nothing.');
        $this->assertCount(8, array_filter($this->log->messages('warning'), static fn (string $message): bool => $message === 'A checkout source reached its own number of declines'));

        $this->decline(1, $spread);
        $this->travel(1)->minutes();
        $this->decline(3, $spread);

        $this->assertCount(1, $this->alerts->posted, 'The pause is alerted once, however many declines see it.');
        $this->assertStringContainsString('Public checkout has paused itself', $this->alerts->posted[0]['text']);
    }

    public function test_a_pause_whose_alert_cannot_be_posted_is_logged_at_error(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $this->alerts->refusing = true;

        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail()));

        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);
        $this->assertSame(['Public checkout paused itself and its alert could not be posted'], $this->log->messages('error'));
    }

    public function test_paid_checkouts_are_counted_and_never_pause(): void
    {
        $email = $this->ownEmail();
        for ($i = 0; $i < 31; $i++) {
            $this->guard()->recordResult($this->ids->next()->value, $this->checkoutAttempt($email), null, true);
        }

        $this->assertTrue($this->start($this->checkoutAttempt($email)));
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state);
        $this->assertSame(31, (int) DB::table('checkout_attempt_counts')->where('source_type', 'emailAddress')->where('minute_start', '>=', now()->startOfMinute())->sum('attempts'));
    }

    public function test_a_pause_number_at_or_below_the_number_for_one_source_is_applied_above_it(): void
    {
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 4);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 2);
        $spread = fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail());

        $this->decline(4, $spread);
        $this->assertSame(CheckoutGuardState::Open, $this->conditions()->now()->state, 'The pause\'s number is applied above one source\'s: five.');
        $this->decline(1, $spread);
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);
    }

    public function test_a_wrong_or_malformed_answer_is_asked_again(): void
    {
        $challenge = $this->challenge();

        foreach ([$challenge.'.wrong', 'no-full-stop', '.response', $challenge.'.', '!!.response'] as $result) {
            $refused = $this->guard()->checkStart($this->checkoutAttempt(), $result);
            $this->assertInstanceOf(Refusal::class, $refused, $result);
            $this->assertSame(RefusalCode::ChallengeNeeded, $refused->code, $result);
            $this->assertSame(['challengeAnswer'], array_keys($refused->fields));
        }
    }

    public function test_an_answer_the_challenge_plugin_cannot_judge_now_does_not_pass_and_is_one_security_event_a_minute(): void
    {
        $challenge = $this->challenge();

        TestChallengePlugin::$refusing = true;

        $minute = CarbonImmutable::now()->utc()->startOfMinute()->addMinute();
        $events = fn (string $type): array => DB::table('security_events')->where('type', $type)->where('subject', ChallengeForm::Checkout->value)
            ->where('window_ends_at', $minute)->pluck('count')->all();
        $before = $events(SecurityEventType::ChallengeNotChecked->value);
        $limits = DB::table('security_events')->where('type', SecurityEventType::FailureLimitReached->value)->count();

        $refused = [];
        for ($i = 0; $i < 2; $i++) {
            $refused[] = $this->refusalOf($this->guard()->checkStart($this->checkoutAttempt(), $this->passingAnswer($challenge)));
        }
        $this->assertSame([RefusalCode::CheckoutPaused, RefusalCode::CheckoutPaused], $refused);
        $this->assertNull($this->app->make(CheckoutPauses::class)->current(), 'A plugin that cannot answer now records no pause: it lifts when the plugin answers.');
        $this->assertSame([], $before);
        $this->assertSame([1], $events(SecurityEventType::ChallengeNotChecked->value), 'One security event of its own type, written once in the minute however many refusals it holds.');
        $this->assertSame($limits, DB::table('security_events')->where('type', SecurityEventType::FailureLimitReached->value)->count(), 'Nothing is written as a failure limit reached.');
        $this->travel(1)->minutes();
        $this->refusalOf($this->guard()->checkStart($this->checkoutAttempt(), $this->passingAnswer($challenge)));
        $this->assertSame([1], DB::table('security_events')->where('type', SecurityEventType::ChallengeNotChecked->value)->where('subject', ChallengeForm::Checkout->value)
            ->where('window_ends_at', $minute->addMinute())->pluck('count')->all(), 'The next minute it lasts is written once more.');
    }

    public function test_an_empty_challenge_setting_is_a_problem_once_more_than_one_challenge_plugin_is_in_use(): void
    {
        $challenges = fn (): Challenges => $this->app->make(Challenges::class);
        $this->assertNull($challenges()->settingProblem(''), 'With one in use, empty means that one.');
        $this->settings->set(ChallengeSettings::PLUGIN, '');
        $this->assertTrue($challenges()->canAsk());

        $this->placeChallengePlugin();

        $this->assertFalse($challenges()->canAsk(), 'With two in use, empty names none.');
        $this->assertStringContainsString('More than one challenge plugin is in use', (string) $challenges()->settingProblem(''));
        $this->assertNull($challenges()->settingProblem($this->challengePlugin->id->value));
    }

    public function test_the_challenge_plugin_the_setting_names_is_not_switched_off_under_it(): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->asAdmin(fn (): InstalledPlugin|Refusal => $administration->changeState($this->challengePlugin, PluginState::Off));

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::StillDependedOn, $changed->code);
        $this->assertStringContainsString(ChallengeSettings::PLUGIN, $changed->message.$changed->devMessage);
    }

    public function test_the_purge_removes_counts_and_claims_older_than_the_window_and_a_day_but_keeps_the_window_a_guard_pause_began_in(): void
    {
        $address = $this->ownAddress();
        $attemptId = $this->ids->next()->value;
        $this->guard()->recordResult($attemptId, new CheckoutAttempt($address), null, false);
        $now = CarbonImmutable::now()->utc();

        $this->purgeAt($now->addHours(24));
        $this->assertSame(1, DB::table('checkout_attempt_counts')->where('source_key', $address)->count(), 'A day on, it is still kept.');
        $this->purgeAt($now->addHours(26));
        $this->assertSame(0, DB::table('checkout_attempt_counts')->where('source_key', $address)->count());
        $this->assertSame(0, DB::table('checkout_guard_claims')->where('claim_key', $attemptId)->count());

        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 1);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $tester = $this->ownAddress();
        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt(null, $tester));
        $this->assertSame(CheckoutGuardState::Paused, $this->conditions()->now()->state);
        $this->purgeAt($now->addHours(50));
        $this->assertSame(1, DB::table('checkout_attempt_counts')->where('source_key', $tester)->count(), 'While the guard\'s pause holds, the window it began in is kept.');
    }

    /**
     * Run the purge as it runs at a moment.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    private function purgeAt(CarbonImmutable $at): void
    {
        (new PurgeCheckoutAttemptCounts)->handle(
            $this->app->make(CheckoutAttemptCounts::class),
            $this->app->make(CheckoutConditions::class),
            new StoppedClock($at),
            $this->app->make(LoggerInterface::class),
        );
    }

    /**
     * How checkout stands for everybody, as read now.
     */
    private function conditions(): CheckoutConditions
    {
        return $this->app->make(CheckoutConditions::class);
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
        return (int) DB::table('checkout_attempt_counts')->where('source_type', 'address')->where('source_key', $address)->sum('declines');
    }

    /**
     * The starts counted against an address in the window now.
     *
     * @param  string  $address  The address.
     */
    private function startsOf(string $address): int
    {
        return (int) DB::table('checkout_attempt_counts')->where('source_type', 'address')->where('source_key', $address)->sum('starts');
    }

    /**
     * The declines of every public form together in the window now.
     */
    private function allDeclinesNow(): int
    {
        return (int) $this->conditions()->allDeclines($this->conditions()->windowStart(CarbonImmutable::now()));
    }

    /**
     * The code of a refusal, failing where the answer is none.
     *
     * @param  true|Refusal  $result  The guard's answer.
     */
    private function refusalOf(true|Refusal $result): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code;
    }
}
