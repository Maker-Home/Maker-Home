<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\Referrals\JoinReferrals;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use App\Services\Memberships\MembershipDays;
use App\Services\Referrals\ReferralCodes;
use App\Support\Referrals\ReferralSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\Joining\JoiningTestCase;
use Tests\Support\MemoryLogger;

/**
 * A join that carries a referral code (docs/design.md REF-1, MEM-4, SEC-10): the code is kept with the
 * purchase, answered nowhere and never refused, and once the join is paid it is recorded as a referral of
 * the member who holds it, with the day, where every rule holds: referrals are offered, the code is on file,
 * its holder is in good standing or grace and is not the joiner, the joiner is new, and the two are not of
 * one household unless the setting allows it. A person referred before keeps the first referral. A failed
 * rule writes nothing and logs the rule, never the code. The join's placing, so each rule has its test.
 */
final class JoinReferralTest extends JoiningTestCase
{
    /** @var array<int, Membership> The membership each joiner's join opened, by the joiner's row key. */
    private array $opened = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(ReferralSettings::ON, true);
    }

    public function test_a_visitor_who_joins_and_pays_with_a_members_code_is_recorded_as_their_referral_on_the_day(): void
    {
        $holder = $this->member();
        $code = $this->codeOf($holder);
        $plan = $this->fixture->plan();
        $body = $this->visitor(['referralCode' => strtolower($code)]);

        $started = $this->join($plan, $body)->assertStatus(201)->assertJsonMissingPath('purchase.referralCode')->assertJsonMissingPath('referralCode');
        $this->assertStringNotContainsString($code, (string) $started->getContent(), 'The code is answered nowhere.');
        $purchaseId = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $this->signAll($purchaseId, $secret);
        $this->payFor($purchaseId, $secret);

        $joiner = $this->peopleAt($body['email'])[0];
        $referral = $this->stored(Referral::class)->where('referred_person_id', $joiner->id)->sole();
        $this->assertSame([$holder->id, $code], [$referral->referrer_person_id, $referral->code]);
        $this->assertSame($this->stored(Membership::class)->where('person_id', $joiner->id)->sole()->id, $referral->membership_id, 'It names the membership the join opened.');
        $this->assertSame($this->app->make(MembershipDays::class)->today(), $this->app->make(MembershipDays::class)->dayOf($referral->created_at));
        $this->assertNull($referral->settled_at);
    }

    public function test_a_code_on_file_for_nobody_joins_as_any_other_and_writes_nothing(): void
    {
        $plan = $this->fixture->plan();
        $body = $this->visitor(['referralCode' => 'ZZZZ-ZZZZ']);

        $started = $this->join($plan, $body)->assertStatus(201)->assertJsonMissingPath('purchase.referralCode');
        $this->signAll((string) $started->json('purchase.id'), (string) $started->json('secret'));
        $this->payFor((string) $started->json('purchase.id'), (string) $started->json('secret'));

        $joiner = $this->peopleAt($body['email'])[0];
        $this->assertSame(0, $this->stored(Referral::class)->where('referred_person_id', $joiner->id)->count());
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $joiner->id)->count(), 'The join is made all the same.');
        $this->join($plan, $this->visitor(['referralCode' => str_repeat('A', 21)]))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_join_with_a_code_while_referrals_are_off_writes_nothing(): void
    {
        $holder = $this->member();
        $code = $this->codeOf($holder);
        $this->settings->set(ReferralSettings::ON, false);
        $body = $this->visitor(['referralCode' => $code]);

        $started = $this->join($this->fixture->plan(), $body)->assertStatus(201);
        $this->signAll((string) $started->json('purchase.id'), (string) $started->json('secret'));
        $this->payFor((string) $started->json('purchase.id'), (string) $started->json('secret'));

        $this->assertSame(0, $this->stored(Referral::class)->where('referrer_person_id', $holder->id)->count());
    }

    public function test_a_holder_not_in_good_standing_or_grace_and_the_joiners_own_code_write_nothing_and_log_the_rule_never_the_code(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $holder = $this->member();
        $code = $this->codeOf($holder);
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $lapsedCode = $this->codeOf($lapsed);

        $this->record($this->people->person(), $lapsedCode, true, 'purchase-lapsed');
        $this->record($holder, $code, false, 'purchase-own');

        $this->assertSame(0, $this->stored(Referral::class)->whereIn('referrer_person_id', [$holder->id, $lapsed->id])->count());
        $logged = json_encode($log->entries(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('purchase-lapsed', $logged);
        $this->assertStringContainsString('the code\'s holder is not in good standing or grace', $logged);
        $this->assertStringContainsString('the code is the joiner\'s own', $logged);
        $this->assertStringNotContainsString($code, $logged);
        $this->assertStringNotContainsString($lapsedCode, $logged);
    }

    public function test_a_person_on_record_a_membership_covered_before_is_new_only_by_the_setting_of_days(): void
    {
        $holder = $this->member();
        $code = $this->codeOf($holder);
        // Paid through thirty days ago.
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        $never = $this->people->person();

        $this->record($lapsed, $code, false, 'purchase-again');
        $this->assertSame(0, $this->stored(Referral::class)->where('referred_person_id', $lapsed->id)->count(), 'Covered before, they are not new.');
        $this->record($never, $code, false, 'purchase-never');
        $this->assertSame(1, $this->stored(Referral::class)->where('referred_person_id', $never->id)->count(), 'Never covered, a person on record is new.');

        $this->settings->set(ReferralSettings::NEW_AFTER_DAYS, 31);
        $this->record($lapsed, $code, false, 'purchase-again');
        $this->assertSame(0, $this->stored(Referral::class)->where('referred_person_id', $lapsed->id)->count(), 'Thirty days are fewer than the setting\'s.');
        $this->settings->set(ReferralSettings::NEW_AFTER_DAYS, 30);
        $this->record($lapsed, $code, false, 'purchase-again');
        $this->assertSame(1, $this->stored(Referral::class)->where('referred_person_id', $lapsed->id)->count(), 'Thirty days are enough.');
    }

    public function test_a_person_of_the_holders_household_is_not_referred_unless_the_setting_allows_it(): void
    {
        $holder = $this->member();
        $minor = $this->people->person();
        $households = $this->app->make(HouseholdRepository::class);
        $household = DB::transaction(static fn (): Household|Refusal => $households->create($holder));
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue(DB::transaction(static fn (): true|Refusal => $households->add($household, $minor)));
        $code = $this->codeOf($holder);

        $this->record($minor, $code, true, 'purchase-household');
        $this->assertSame(0, $this->stored(Referral::class)->where('referred_person_id', $minor->id)->count());

        $this->settings->set(ReferralSettings::WITHIN_HOUSEHOLD, true);
        $this->record($minor, $code, true, 'purchase-household');
        $this->assertSame(1, $this->stored(Referral::class)->where('referred_person_id', $minor->id)->count());
    }

    public function test_a_person_referred_before_keeps_the_first_referral(): void
    {
        $first = $this->member();
        $second = $this->member();
        $joiner = $this->people->person();

        $this->record($joiner, $this->codeOf($first), true, 'purchase-first');
        $this->record($joiner, $this->codeOf($second), true, 'purchase-second');

        $this->assertSame([$first->id], $this->stored(Referral::class)->where('referred_person_id', $joiner->id)->pluck('referrer_person_id')->all());
    }

    /**
     * A person in good standing: a new one, or one given.
     *
     * @param  ?Person  $person  The person; a new one when null.
     */
    private function member(?Person $person = null): Person
    {
        return $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding(holder: $person)->person_id)->sole();
    }

    /**
     * A person's referral code, made as the operation makes it.
     *
     * @param  Person  $person  The person.
     */
    private function codeOf(Person $person): string
    {
        $code = $this->app->make(ReferralCodes::class)->give($person);
        $this->assertInstanceOf(ReferralCode::class, $code);

        return $code->code;
    }

    /**
     * Place a person's join with a code as placing does: a new membership of theirs, and the one call.
     *
     * @param  Person  $joiner  The person who joins.
     * @param  string  $code  The code typed.
     * @param  bool  $newPerson  Whether the join made them.
     * @param  string  $purchaseId  The purchase the log names.
     */
    private function record(Person $joiner, string $code, bool $newPerson, string $purchaseId): void
    {
        $this->opened[$joiner->id] ??= $this->fixture->inGoodStanding(holder: $joiner);
        $membership = $this->opened[$joiner->id];
        DB::transaction(function () use ($joiner, $membership, $code, $newPerson, $purchaseId): void {
            $this->app->make(JoinReferrals::class)->recordReferral($joiner, $membership, $code, $newPerson, $purchaseId);
        });
    }
}
