<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralRewardType;
use App\Enums\Referrals\ReferralSettlement;
use App\Enums\Referrals\ReferralStatus;
use App\Jobs\Referrals\SendReferralRewardNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Refund;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipCoverage;
use App\Services\Memberships\MembershipDays;
use App\Services\Referrals\ReferralNotices;
use App\Services\Referrals\ReferralSettling;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\MembershipDetails;
use App\Support\Referrals\ReferralSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * Settling referrals and giving their rewards (docs/design.md REF-3, REF-4, PAY-41, PAY-73, NTF-3, P6, P7):
 * where a referral stands is worked out from its membership's term lines at each read; the daily job settles
 * each one that qualified once, giving the referring member free months or credit, as the setting says, by
 * the referral as its source record, and tells them while the notice is enabled; nothing is ever owed. A
 * payment, so the full set, with the clock stopped.
 */
final class SettleReferralsTest extends ReferralSettlingTestCase
{
    /** What an admin who reads referrals holds. */
    private const array ADMIN = [Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonIdentify, Permission::MembersPersonListView];

    public function test_two_paid_monthly_terms_are_pending_with_the_day_it_qualifies_and_the_third_gives_free_months_once(): void
    {
        $referrer = $this->referrer();
        $referral = $this->referralOf($referrer);
        $from = $this->fixture->day(-40);
        $terms = $this->monthlyTerms($referral, [true, true, false], $from);
        $third = (new BillingDay($from))->monthsAfter($from, 2);

        $pending = $this->getStatus($referral);
        $this->assertSame([ReferralStatus::Pending, null, max($third, $this->fixture->day(0)), false], [$pending->status, $pending->detail, $pending->qualifiesOn, $pending->qualified]);
        $this->settle();
        $this->assertFalse($this->fresh($referral)->isSettled(), 'Two paid terms do not qualify.');

        $this->pay($terms[2]);
        $this->assertTrue($this->getStatus($referral)->qualified);
        $this->settle();
        $this->settle();

        $settled = $this->fresh($referral);
        $this->assertSame(ReferralSettlement::Rewarded, $settled->settlement);
        $grant = $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->sole();
        $this->assertSame([$this->membershipOf($referrer)->id, 1, ReferralSettling::REASON, null, null], [$grant->membership_id, $grant->months, $grant->reason, $grant->granted_by_person_id, $grant->granted_by_integration_key_id]);
        $this->assertSame(1, $this->stored(FreeMonthGrant::class)->where('membership_id', $grant->membership_id)->count(), 'Two runs give once.');
        $standing = $this->getStatus($referral);
        $this->assertSame([ReferralStatus::Rewarded, ReferralRewardType::FreeMonths, 1, $grant->public_id, null], [$standing->status, $standing->reward?->type, $standing->reward?->months, $standing->reward?->freeMonthGrantId?->value, $standing->reward?->creditId]);
        $this->assertSystemsEntry($grant->public_id, 'created');
        $this->assertSystemsEntry($referral->public_id, 'updated');

        [, $admin] = $this->signedIn(self::ADMIN);
        $this->callOperation('GET', '/api/v1/referrals/'.$referral->public_id, null, $admin)->assertStatus(200)
            ->assertJsonPath('status', 'rewarded')->assertJsonPath('detail', null)->assertJsonPath('reward.type', 'freeMonths')
            ->assertJsonPath('reward.months', 1)->assertJsonPath('reward.freeMonthGrantId', $grant->public_id)->assertJsonPath('reward.membershipId', $this->membershipOf($referrer)->public_id)->assertJsonPath('reward.creditId', null)
            ->assertJsonPath('settledAt', fn (mixed $at): bool => is_string($at) && $at !== '');
        [, $own] = $this->signedIn(person: $referrer);
        $listed = $this->callOperation('GET', '/api/v1/people/'.$referrer->public_id.'/referrals', null, $own)->assertStatus(200)
            ->assertJsonPath('items.0.id', $referral->public_id)->assertJsonPath('items.0.status', 'rewarded');
        foreach (['settledAt', 'detail', 'qualifiesOn', 'reward'] as $hidden) {
            $listed->assertJsonMissingPath('items.0.'.$hidden);
        }
    }

    public function test_credit_is_given_once_with_its_amount_and_record_shows_in_the_balance_and_is_found_whatever_the_setting_says_later(): void
    {
        $this->settings->set(ReferralSettings::REWARD, ReferralRewardType::Credit->value);
        $this->settings->set(ReferralSettings::CREDIT_AMOUNT, 1500);
        $referrer = $this->referrer();
        $reader = $this->app->make(LedgerReader::class);
        $referral = $this->referralOf($referrer);
        $this->monthlyTerms($referral, [true, true, true]);

        $this->settle();
        $this->settle();

        $credit = $this->stored(Credit::class)->where('source_record', 'referral:'.$referral->public_id)->sole();
        $this->assertSame([$referrer->id, 1500, self::CURRENCY, ReferralSettling::REASON, false, false], [$credit->payer_person_id, $credit->amount, $credit->currency, $credit->reason, $credit->awaiting_decision, $credit->brought_by_import]);
        $this->assertSame(1, $this->stored(Credit::class)->where('payer_person_id', $referrer->id)->count(), 'Two runs give once.');
        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement);
        $this->assertSame(1500, $reader->balance($referrer)->inCredit->amount);
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->count());
        $this->assertSystemsEntry($credit->public_id, 'created');
        $this->assertSystemsEntry($referral->public_id, 'updated');

        $this->settings->set(ReferralSettings::REWARD, ReferralRewardType::FreeMonths->value);
        $reward = $this->getStatus($referral)->reward;
        $this->assertSame([ReferralRewardType::Credit, 1500, $credit->public_id, null], [$reward?->type, $reward?->amount?->amount, $reward?->creditId?->value, $reward?->months], 'The reward is found by its record, whatever the setting says now.');

        $spent = $this->ledger()->spendCredit($this->ledgerRows->invoice($referrer, [1000]));
        $this->assertSame([1000, 500], [$spent, $reader->balance($referrer)->inCredit->amount], 'It is spent on what the referrer owes next.');
    }

    public function test_a_refunded_second_term_a_lapse_and_an_end_give_nothing_each_with_its_detail(): void
    {
        $referrer = $this->referrer();
        $refunded = $this->referralOf($referrer);
        $terms = $this->monthlyTerms($refunded, [true, true, false]);
        $payment = $terms[1]['payment'];
        $this->assertNotNull($payment);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Back.', [new RefundPart($terms[1]['line'], self::PRICE)])));
        $this->pay($terms[2]);
        $lapsed = $this->referralOf($referrer, $this->fixture->lapsed());
        $this->monthlyTerms($lapsed, [true], $this->fixture->day(-60));
        $ended = $this->referralOf($referrer);
        $this->monthlyTerms($ended, [true]);
        [$admin] = $this->signedIn();
        $this->assertInstanceOf(Membership::class, $this->app->make(MembershipRepository::class)->end($this->stored(Membership::class)->whereKey($ended->membership_id)->sole(), null, 'Moved away.', ActedBy::person($admin)));

        $this->settle();

        foreach ([[$refunded, ReferralDetail::Refunded], [$lapsed, ReferralDetail::Lapsed], [$ended, ReferralDetail::Ended]] as [$referral, $detail]) {
            $standing = $this->getStatus($referral);
            $this->assertSame([ReferralStatus::NoReward, $detail, null, null], [$standing->status, $standing->detail, $standing->qualifiesOn, $standing->reward], $detail->value);
            $this->assertFalse($this->fresh($referral)->isSettled(), $detail->value);
        }
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('membership_id', $this->membershipOf($referrer)->id)->count(), 'Nothing is given.');
    }

    public function test_a_month_a_free_month_covered_neither_counts_nor_breaks_the_run(): void
    {
        $referral = $this->referralOf($this->referrer());
        $from = $this->fixture->day(-70);
        $terms = $this->monthlyTerms($referral, [true, 'free', true, false], $from);

        $this->settle();
        $pending = $this->getStatus($referral);
        $this->assertSame([ReferralStatus::Pending, max((new BillingDay($from))->monthsAfter($from, 3), $this->fixture->day(0))], [$pending->status, $pending->qualifiesOn], 'The free month is not counted.');

        $this->pay($terms[3]);
        $this->settle();

        $this->assertSame(ReferralStatus::Rewarded, $this->getStatus($referral)->status, 'The free month did not break the run.');
    }

    public function test_an_annual_membership_qualifies_on_the_thirtieth_day_of_its_payment_and_one_refunded_on_the_twentieth_never(): void
    {
        $start = CarbonImmutable::now()->subDays(30);
        $this->travelTo($start);
        $referrer = $this->referrer();
        $kept = $this->referralOf($referrer);
        $refunded = $this->referralOf($referrer);
        $year = static fn (string $from): string => MembershipDetails::addDays((new BillingDay($from))->monthsAfter($from, 12), -1);
        $this->term($kept, $this->fixture->day(0), $year($this->fixture->day(0)));
        $toRefund = $this->term($refunded, $this->fixture->day(0), $year($this->fixture->day(0)));
        $days = $this->app->make(MembershipDays::class);
        $qualifiesOn = $days->dayOf($start->addDays(30));

        $this->travelTo($start->addDays(20));
        $this->assertNotNull($toRefund['payment']);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($toRefund['payment'], 'refund.'.$this->unknownId()->value, 'Back.', [new RefundPart($toRefund['line'], self::PRICE)])));
        $this->travelTo($start->addDays(29));
        $this->settle();
        $this->assertSame([ReferralStatus::Pending, $qualifiesOn, false], [$this->getStatus($kept)->status, $this->getStatus($kept)->qualifiesOn, $this->fresh($kept)->isSettled()], 'Day 29 is pending.');

        $this->travelTo($start->addDays(30));
        $this->settle();

        $this->assertSame(ReferralStatus::Rewarded, $this->getStatus($kept)->status, 'Day 30 is rewarded.');
        $this->assertSame([ReferralStatus::NoReward, ReferralDetail::Refunded], [$this->getStatus($refunded)->status, $this->getStatus($refunded)->detail]);
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$refunded->public_id)->count());
    }

    public function test_a_referrer_whose_membership_is_canceled_gets_no_free_months_and_one_lapsed_no_credit(): void
    {
        $canceled = $this->referrer();
        [$admin] = $this->signedIn();
        $this->assertInstanceOf(Membership::class, $this->app->make(MembershipRepository::class)->cancel($this->membershipOf($canceled), ActedBy::person($admin)));
        $notRenewing = $this->referralOf($canceled);
        $this->monthlyTerms($notRenewing, [true, true, true]);
        $this->settle();
        $this->settings->set(ReferralSettings::REWARD, ReferralRewardType::Credit->value);
        $lapsed = $this->holderOf($this->fixture->lapsed());
        $notMember = $this->referralOf($lapsed);
        $this->monthlyTerms($notMember, [true, true, true]);
        $this->settle();

        $this->assertSame([ReferralSettlement::ReferrerNotRenewing, ReferralSettlement::ReferrerNotMember], [$this->fresh($notRenewing)->settlement, $this->fresh($notMember)->settlement]);
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$notRenewing->public_id)->count(), 'No grant.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $lapsed->id)->count(), 'No credit.');
        $standing = $this->getStatus($notRenewing);
        $this->assertSame([ReferralStatus::NoReward, ReferralDetail::ReferrerNotRenewing, null], [$standing->status, $standing->detail, $standing->reward]);
    }

    public function test_one_household_at_settling_settles_same_plan_and_with_the_setting_is_rewarded(): void
    {
        foreach ([false, true] as $allowed) {
            $this->settings->set(ReferralSettings::WITHIN_HOUSEHOLD, $allowed);
            $family = $this->fixture->family();
            $referral = new Referral(['referrer_person_id' => $family['payer']->id, 'referred_person_id' => $family['adult']->id, 'membership_id' => $family['membership']->id, 'code' => 'RF'.strtoupper(bin2hex(random_bytes(3)))]);
            DB::transaction(static fn (): bool => $referral->save());
            $this->monthlyTerms($referral, [true, true, true]);

            $this->settle();

            $this->assertSame($allowed ? ReferralSettlement::Rewarded : ReferralSettlement::SamePlan, $this->fresh($referral)->settlement);
            $this->assertSame($allowed ? 1 : 0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->count());
        }
        $this->settings->set(ReferralSettings::WITHIN_HOUSEHOLD, false);
    }

    public function test_a_referral_older_than_the_window_is_not_read_and_one_within_it_is_settled_with_referrals_off(): void
    {
        $this->settings->set(ReferralSettings::MONTHS_IN_ROW, 1);
        $this->settings->set(ReferralSettings::ANNUAL_DAYS, 1);
        $this->settings->set(ReferralSettings::ON, false);
        $referrer = $this->referrer();
        $this->travelTo(CarbonImmutable::now()->subDays(63));
        $old = $this->referralOf($referrer);
        $this->monthlyTerms($old, [true], $this->fixture->day(-10));
        $this->travelBack();
        $this->travelTo(CarbonImmutable::now());
        $recent = $this->referralOf($referrer);
        $this->monthlyTerms($recent, [true]);
        $this->assertTrue($this->getStatus($old)->qualified, 'It qualified, and is past the window.');

        $this->settle();

        $this->assertFalse($this->fresh($old)->isSettled(), 'One older than the window is never read again.');
        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($recent)->settlement, 'A referral recorded is settled while referrals are off.');
    }

    public function test_a_merge_of_the_referrer_or_the_person_referred_between_two_runs_rewards_once(): void
    {
        $merged = $this->referrer();
        $kept = $this->referrer();
        $byMerged = $this->referralOf($merged);
        $termsOfMerged = $this->monthlyTerms($byMerged, [true, true, false]);
        $referrer = $this->referrer();
        $ofMerged = $this->referralOf($referrer);
        $termsOfReferred = $this->monthlyTerms($ofMerged, [true, true, false]);
        $referredKept = $this->people->person();
        $referred = $this->stored(Person::class)->whereKey($ofMerged->referred_person_id)->sole();
        $this->settle();

        $merger = $this->app->make(PersonMerger::class);
        $this->assertInstanceOf(Person::class, $merger->merge($kept, $merged));
        $this->assertInstanceOf(Person::class, $merger->merge($referredKept, $referred));
        $this->pay($termsOfMerged[2]);
        $this->pay($termsOfReferred[2]);
        $this->settle();
        $this->settle();

        $grant = $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$byMerged->public_id)->sole();
        $this->assertSame($kept->id, $this->fresh($byMerged)->referrer_person_id);
        $this->assertTrue($this->app->make(MembershipCoverage::class)->covers($this->stored(Membership::class)->whereKey($grant->membership_id)->sole(), $kept->id), 'The person kept is rewarded.');
        $this->assertSame([ReferralSettlement::Rewarded, $referredKept->id], [$this->fresh($ofMerged)->settlement, $this->fresh($ofMerged)->referred_person_id]);
        $this->assertSame(1, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$ofMerged->public_id)->count(), 'Rewarded once.');
    }

    public function test_the_notice_is_sent_once_while_enabled_never_while_not_and_never_names_the_person_referred(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile('https://frontend.example.org');
        $this->settings->set(ReferralSettings::REWARD_NOTICES_ENABLED, true);
        $referrer = $this->referrer();
        $told = $this->referralOf($referrer);
        $this->monthlyTerms($told, [true, true, true]);
        $this->settle();
        $this->settle();
        $this->settings->set(ReferralSettings::REWARD_NOTICES_ENABLED, false);
        $silent = $this->referralOf($referrer);
        $this->monthlyTerms($silent, [true, true, true]);
        $this->settle();

        $this->assertSame([$told->public_id], $this->noticesOf($told, $silent), 'Pushed once, and never while the notice is off.');
        $this->assertFalse($this->app->make(ReferralNotices::class)->send($told->public_id), 'Nothing is sent while it is off.');
        $this->settings->set(ReferralSettings::REWARD_NOTICES_ENABLED, true);
        (new SendReferralRewardNotice($told->public_id))->handle($this->app->make(ReferralNotices::class));
        $this->settings->set(ReferralSettings::REWARD_NOTICES_ENABLED, false);

        $sent = array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === ReferralNotices::REWARDED && $one['origin'] === ReferralNotices::REWARDED.'.'.$told->public_id));
        $this->assertCount(1, $sent);
        $this->assertSame($referrer->id, $sent[0]['target']->recipient->person?->id);
        $this->assertSame(['1 free month', 'https://frontend.example.org/portal/referrals'], [$sent[0]['target']->parameters['reward'], $sent[0]['target']->parameters['referralsLink']]);
        $referred = $this->stored(Person::class)->whereKey($told->referred_person_id)->sole();
        $this->assertStringNotContainsString($referred->display_name, json_encode($sent[0]['target']->parameters, JSON_THROW_ON_ERROR), 'The person referred is never named.');
    }

    public function test_the_statements_of_a_run_do_not_grow_with_the_referrals_it_reads(): void
    {
        $referrer = $this->referrer();
        $this->monthlyTerms($this->referralOf($referrer), [true]);
        $this->settle();
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $this->settle();
        $one = $count;
        foreach (range(1, 4) as $more) {
            $this->monthlyTerms($this->referralOf($referrer), [true, true]);
        }
        $count = 0;
        $this->settle();

        $this->assertSame($one, $count, 'Five pending referrals cost a run what one does.');
    }

    /**
     * Assert that the trail holds one entry of an act on a record, by the system.
     *
     * @param  string  $recordId  The record's public id.
     * @param  string  $action  The act.
     */
    private function assertSystemsEntry(string $recordId, string $action): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->where('action', $action)->sole();
        $this->assertSame(['system', null, null], [$entry->actor_type, $entry->actor_person_id, $entry->actor_integration_key_id], $recordId);
    }
}
