<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\Referrals\JoinReferrals;
use App\Contracts\SettingsReader;
use App\Models\Memberships\Membership;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Memberships\MembershipCoverage;
use App\Services\Memberships\MembershipDays;
use App\Support\Referrals\ReferralSettings;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Recording a referral when a join is placed (docs/design.md REF-1, MEM-4, SEC-10), inside the charge's own
 * transaction and under the locks placing already holds, so it takes none of its own: one joining of a
 * person is placed at a time, and so one referral of them is written at a time. It is never refused and
 * never fails placing, and nothing it decides is told to the person who joined.
 *
 * A row is written only where every rule holds: referrals are offered; the code typed reads as a code on
 * file; its holder is in good standing or grace now and is not the joiner; the joiner is new, which a person
 * the join made always is, and a person on record is where no membership ever covered them, or, by the
 * setting, where the last one that did ended long enough before; and, unless the setting allows it, the
 * joiner is not of the holder's household and is not covered by a membership the holder is covered by or
 * pays for. A person referred before keeps the first referral. Where a rule fails nothing is written, and
 * one line is logged at info naming the purchase and the rule, never the code.
 */
final readonly class JoinReferralService implements JoinReferrals
{
    /**
     * @param  ReferralCodes  $codes  The code typed, as a code on file.
     * @param  SettingsReader  $settings  Whether referrals are offered, who counts as new, and whether one household may refer itself.
     * @param  MembershipStatuses  $statuses  Whether the holder is in good standing or grace, and the last day each earlier membership covered the joiner.
     * @param  HouseholdRepository  $households  The household each is in.
     * @param  MembershipCoverage  $coverage  Whether the holder gains from a membership that covers the joiner.
     * @param  MembershipDays  $days  Today.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ReferralCodes $codes,
        private SettingsReader $settings,
        private MembershipStatuses $statuses,
        private HouseholdRepository $households,
        private MembershipCoverage $coverage,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Record the referral where every rule holds.
     *
     * @param  Person  $joiner  The person who joined.
     * @param  Membership  $membership  The membership the join opened.
     * @param  ?string  $code  The code as typed; null where none was.
     * @param  bool  $newPerson  Whether the join made the person.
     * @param  string  $purchaseId  The purchase's public id.
     */
    #[\Override]
    public function recordReferral(Person $joiner, Membership $membership, ?string $code, bool $newPerson, string $purchaseId): void
    {
        if ($code === null) {
            return;
        }
        if (! $this->settings->boolean(ReferralSettings::ON)) {
            $this->notRecorded($purchaseId, 'referrals are not offered');

            return;
        }
        $held = $this->codes->find($code);
        $holder = $held === null ? null : Person::query()->whereKey($held->person_id)->first();
        if ($held === null || $holder === null) {
            $this->notRecorded($purchaseId, 'the code is not on file');

            return;
        }
        if ($holder->id === $joiner->id) {
            $this->notRecorded($purchaseId, 'the code is the joiner\'s own');

            return;
        }
        if (! ($this->statuses->getStatusNow($holder)->standing?->isMember() ?? false)) {
            $this->notRecorded($purchaseId, 'the code\'s holder is not in good standing or grace');

            return;
        }
        $earlier = $newPerson ? [] : $this->membershipsCovering($joiner, $membership);
        if (! $newPerson && ! $this->isNew($earlier)) {
            $this->notRecorded($purchaseId, 'the joiner is not new');

            return;
        }
        if (! $this->settings->boolean(ReferralSettings::WITHIN_HOUSEHOLD) && $this->shareHousehold($joiner, $holder, [$membership, ...$earlier])) {
            $this->notRecorded($purchaseId, 'the joiner shares a household or a membership with the code\'s holder');

            return;
        }
        if (Referral::query()->where('referred_person_id', $joiner->id)->exists()) {
            $this->notRecorded($purchaseId, 'the joiner was referred before');

            return;
        }
        $referral = new Referral(['referrer_person_id' => $holder->id, 'referred_person_id' => $joiner->id, 'membership_id' => $membership->id, 'code' => $held->code]);
        $referral->save();
        $this->log->info('A join was recorded as a referral', ['purchaseId' => $purchaseId, 'referralId' => $referral->public_id]);
    }

    /**
     * Every membership but the one the join opened that covers or covered the joiner: one they held alone,
     * and one of a household they ever had a place in.
     *
     * @param  Person  $joiner  The joiner.
     * @param  Membership  $opened  The membership the join opened.
     * @return list<Membership>
     */
    private function membershipsCovering(Person $joiner, Membership $opened): array
    {
        $households = HouseholdMember::query()->where('person_id', $joiner->id)->pluck('household_id')->all();

        return array_values(Membership::query()->whereKeyNot($opened->id)->where(static function (Builder $query) use ($joiner, $households): void {
            $query->where(static fn (Builder $own): Builder => $own->where('person_id', $joiner->id)->whereNull('household_id'));
            if ($households !== []) {
                $query->orWhereIn('household_id', $households);
            }
        })->orderBy('id')->get()->all());
    }

    /**
     * Whether a person on record counts as new, by the earlier memberships that covered them: where none was
     * ever paid for, or, where the setting gives days, where the last day any of them covered is at least that
     * many days before today.
     *
     * @param  list<Membership>  $earlier  The earlier memberships that covered them.
     */
    private function isNew(array $earlier): bool
    {
        $today = $this->days->today();
        $last = null;
        foreach ($earlier === [] ? [] : $this->statuses->getDetailsByMembership($earlier) as $details) {
            if ($details->spans === []) {
                continue;
            }
            $day = $details->paidThrough() ?? $today;
            if ($details->endsOn !== null && $details->endsOn < $day) {
                $day = $details->endsOn;
            }
            $last = $last === null || $day > $last ? $day : $last;
        }
        if ($last === null) {
            return true;
        }
        $after = $this->settings->integer(ReferralSettings::NEW_AFTER_DAYS);

        return $after > 0 && $last <= (new \DateTimeImmutable($today, new \DateTimeZone('UTC')))->modify('-'.$after.' days')->format('Y-m-d');
    }

    /**
     * Whether the joiner is of the holder's household, or is covered by a membership that has not ended and
     * that covers the holder or that the holder pays for.
     *
     * @param  Person  $joiner  The joiner.
     * @param  Person  $holder  The code's holder.
     * @param  list<Membership>  $joinersMemberships  The memberships that cover or covered the joiner, the one opened among them.
     */
    private function shareHousehold(Person $joiner, Person $holder, array $joinersMemberships): bool
    {
        $joinersHousehold = $this->households->findForPerson($joiner);
        if ($joinersHousehold !== null && $joinersHousehold->id === $this->households->findForPerson($holder)?->id) {
            return true;
        }
        $today = $this->days->today();
        foreach ($joinersMemberships as $covering) {
            if (($covering->ends_on === null || $covering->ends_on >= $today) && $this->coverage->gainsFrom($covering, $holder->id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Log that a join wrote no referral, and why.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @param  string  $rule  The rule that failed, in words.
     */
    private function notRecorded(string $purchaseId, string $rule): void
    {
        $this->log->info('A join with a referral code was not recorded as a referral', ['purchaseId' => $purchaseId, 'rule' => $rule]);
    }
}
