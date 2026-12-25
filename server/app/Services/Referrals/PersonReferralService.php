<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Referrals\PersonReferrals;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use App\Support\Referrals\PersonReferralDetails;

/**
 * What a person's record says of their referrals (REF-1, REF-4, P6): their code, the counts of
 * the referrals they made by where each stands now, and the referral they joined by with its referrer, each
 * worked out at each read. For a page of people it reads their codes, the referrals they made, the referrals
 * they joined by and those referrers once each, with where every referral stands asked of
 * {@see ReferralStatusService} once, so a page costs the same however many referrals its people made.
 */
final readonly class PersonReferralService implements PersonReferrals
{
    /**
     * @param  ReferralStatusService  $referralStatus  Where each referral stands.
     * @param  ReferralCodes  $codes  The link a code is handed on with.
     */
    public function __construct(private ReferralStatusService $referralStatus, private ReferralCodes $codes) {}

    /**
     * The facts of each of some people.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, PersonReferralDetails> By the people's row keys, every one given.
     */
    #[\Override]
    public function getSummariesByPerson(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $codes = ReferralCode::query()->whereIn('person_id', $personKeys)->pluck('code', 'person_id')->all();
        /** @var list<Referral> $made */
        $made = array_values(Referral::query()->whereIn('referrer_person_id', $personKeys)->get()->all());
        /** @var list<Referral> $joinedBy */
        $joinedBy = array_values(Referral::query()->whereIn('referred_person_id', $personKeys)->get()->all());
        $referrerKeys = array_values(array_unique(array_map(static fn (Referral $referral): int => $referral->referrer_person_id, $joinedBy)));
        /** @var array<int, Person> $referrers */
        $referrers = $referrerKeys === [] ? [] : Person::query()->whereKey($referrerKeys)->get()->keyBy('id')->all();
        $standings = $this->referralStatus->of([...$made, ...$joinedBy]);

        $counts = [];
        foreach ($made as $referral) {
            $status = $standings[$referral->id]->status->value;
            $counts[$referral->referrer_person_id][$status] = ($counts[$referral->referrer_person_id][$status] ?? 0) + 1;
        }
        $byReferred = [];
        foreach ($joinedBy as $referral) {
            $byReferred[$referral->referred_person_id] = $referral;
        }
        $details = [];
        foreach ($personKeys as $key) {
            $none = PersonReferralDetails::none();
            $referral = $byReferred[$key] ?? null;
            $code = $codes[$key] ?? null;
            $code = is_string($code) ? $code : null;
            $details[$key] = new PersonReferralDetails(
                $code,
                array_replace($none->counts, $counts[$key] ?? []),
                $referral?->publicId(),
                $referral === null ? null : ($referrers[$referral->referrer_person_id] ?? null),
                $referral === null ? null : $standings[$referral->id]->status,
                $code === null ? null : $this->codes->linkOf($code),
            );
        }

        return $details;
    }
}
