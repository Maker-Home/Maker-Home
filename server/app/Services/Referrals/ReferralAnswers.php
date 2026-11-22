<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Referrals\ReferralStatus;
use App\Http\Resources\Referrals\Referral as Answer;
use App\Http\Resources\Referrals\ReferralReward;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\SeenClasses;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The referrals as the API lists and reads them (docs/design.md REF-1, REF-4, SEC-10): the newest first,
 * paged by cursor, each with where it stands now as {@see ReferralStanding} works it out. A page reads its
 * referrals, the people they name and whose names the caller may see once each, kept for the answer writer,
 * so it costs the same however long it is. A list kept to some statuses keeps them among the rows of each page it reads, so a page may be
 * shorter than asked, and its cursor reads on.
 */
final readonly class ReferralAnswers
{
    /**
     * @param  CursorPager  $pager  Pages the referrals.
     * @param  ReferralStanding  $standing  Where each stands.
     * @param  VisibleClassesOfMany  $many  Whose names the caller may see.
     * @param  MembershipDays  $days  The day each was made, in the organization's time zone.
     * @param  SeenClasses  $kept  Keeps what the caller sees of each person for their request, so the answer does not ask it again.
     */
    public function __construct(
        private CursorPager $pager,
        private ReferralStanding $standing,
        private VisibleClassesOfMany $many,
        private MembershipDays $days,
        private SeenClasses $kept,
    ) {}

    /**
     * One page of the referrals, the newest first.
     *
     * @param  ?int  $referrerKey  Only those this person made, by row key; null for every referrer.
     * @param  ?int  $referredKey  Only that of this person, by row key; null for every person referred.
     * @param  list<ReferralStatus>  $statuses  Only those standing one of these ways now; none for every one.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is asking, whose names they may see.
     * @return Page<Answer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?int $referrerKey, ?int $referredKey, array $statuses, PageRequest $page, Caller $caller): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Referral::query()->orderByDesc('id');
        if ($referrerKey !== null) {
            $query->where('referrer_person_id', $referrerKey);
        }
        if ($referredKey !== null) {
            $query->where('referred_person_id', $referredKey);
        }
        /** @var Page<Referral>|Refusal $read */
        $read = $this->pager->page($query, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return new Page($this->answers($read->items, $statuses, $caller), $read->nextCursor);
    }

    /**
     * One referral, as a row of the list gives it.
     *
     * @param  Referral  $referral  The referral.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Referral $referral, Caller $caller): Answer
    {
        return $this->answers([$referral], [], $caller)[0];
    }

    /**
     * The answers for some referrals, in their order, those standing one of some ways alone where any are asked.
     *
     * @param  list<Referral>  $referrals  The referrals.
     * @param  list<ReferralStatus>  $statuses  The ways kept; none for every one.
     * @param  Caller  $caller  Who is asking.
     * @return list<Answer>
     */
    private function answers(array $referrals, array $statuses, Caller $caller): array
    {
        if ($referrals === []) {
            return [];
        }
        $standings = $this->standing->of($referrals);
        $keys = [];
        foreach ($referrals as $referral) {
            $keys[] = $referral->referrer_person_id;
            $keys[] = $referral->referred_person_id;
        }
        /** @var list<Person> $people */
        $people = array_values(Person::query()->whereKey(array_values(array_unique($keys)))->get()->all());
        $seen = $this->many->visibleClassesOfMany($caller, $people);
        $named = [];
        foreach ($people as $person) {
            // Kept for the caller's request, so the answer writer asks nothing more of each person named.
            $classes = $this->kept->of($caller, $person->publicId(), static fn (): array => $seen[$person->public_id] ?? []);
            if (in_array(VisibilityClass::Name, $classes, true)) {
                $named[$person->id] = PersonSummary::of($person);
            }
        }
        $answers = [];
        foreach ($referrals as $referral) {
            $standing = $standings[$referral->id];
            if ($statuses !== [] && ! in_array($standing->status, $statuses, true)) {
                continue;
            }
            $answers[] = new Answer(
                $referral->publicId(),
                $named[$referral->referrer_person_id] ?? null,
                $named[$referral->referred_person_id] ?? null,
                $referral->code,
                $this->days->dayOf($referral->created_at),
                $standing->status,
                $standing->detail,
                $standing->qualifiesOn,
                $referral->settled_at,
                ReferralReward::of($standing->reward),
            );
        }

        return $answers;
    }
}
