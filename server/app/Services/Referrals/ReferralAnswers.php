<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Referrals\ReferralSettlement;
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
 * so it costs the same however long it is.
 *
 * A list kept to some statuses is kept to them before it is paged (docs/design.md API-5). A settled
 * referral stands as its stored settlement says, a condition of the query. One not settled is pending or
 * earned nothing, never rewarded, so where both of those are asked every referral not settled is kept by
 * the query alone. Where only one of them is, which it is is decided by {@see ReferralStanding::of()}
 * alone, so it is asked of every referral not settled that the other filters keep, {@see BATCH} at a time,
 * each batch in a fixed number of statements, before the page; the row keys of those that stand so are
 * then a condition of the query. A referral that earned nothing by a refund, an end or a lapse is never
 * settled, so that set grows with the referrals: no stored column tells it from a pending one.
 */
final readonly class ReferralAnswers
{
    /** How many referrals not settled where each stands is asked of at once. */
    private const int BATCH = 500;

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
        if ($statuses !== [] && array_diff(array_map(static fn (ReferralStatus $status): string => $status->value, ReferralStatus::cases()), array_map(static fn (ReferralStatus $status): string => $status->value, $statuses)) !== []) {
            $query = $this->keptTo($query, $statuses);
        }
        /** @var Page<Referral>|Refusal $read */
        $read = $this->pager->page($query, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return new Page($this->answers($read->items, $caller), $read->nextCursor);
    }

    /**
     * One referral, as a row of the list gives it.
     *
     * @param  Referral  $referral  The referral.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Referral $referral, Caller $caller): Answer
    {
        return $this->answers([$referral], $caller)[0];
    }

    /**
     * A query of referrals kept to those standing one of some ways now: the settled by their stored
     * settlement, and those not settled by where {@see ReferralStanding::of()} says each stands, asked of
     * every one the query keeps before it is paged, unless both ways one not settled can stand are asked.
     *
     * @param  Builder<Model>  $query  The referrals, filtered and ordered; it is changed and given back.
     * @param  non-empty-list<ReferralStatus>  $statuses  The ways kept, not every one.
     * @return Builder<Model>
     */
    private function keptTo(Builder $query, array $statuses): Builder
    {
        $judged = [];
        $pending = in_array(ReferralStatus::Pending, $statuses, true);
        $rewarded = in_array(ReferralStatus::Rewarded, $statuses, true);
        $noReward = in_array(ReferralStatus::NoReward, $statuses, true);
        if ($pending && $noReward) {
            // Not every way is asked, so rewarded is not; one not settled is pending or earned nothing, so it is kept without asking which.
            return $query->where(static fn (Builder $kept): Builder => $kept->whereNull('settlement')->orWhere('settlement', '<>', ReferralSettlement::Rewarded->value));
        }
        if ($pending || $noReward) {
            $after = 0;
            do {
                /** @var list<Referral> $batch */
                $batch = array_values((clone $query)->reorder()->whereNull('settlement')->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->get()->all());
                foreach ($this->standing->of($batch) as $key => $view) {
                    if (in_array($view->status, $statuses, true)) {
                        $judged[] = $key;
                    }
                }
                $after = $batch === [] ? $after : $batch[count($batch) - 1]->id;
            } while (count($batch) === self::BATCH);
        }

        return $query->where(static function (Builder $kept) use ($judged, $rewarded, $noReward): void {
            $kept->whereRaw('id = any(?::bigint[])', ['{'.implode(',', $judged).'}']);
            if ($rewarded) {
                $kept->orWhere('settlement', ReferralSettlement::Rewarded->value);
            }
            if ($noReward) {
                $kept->orWhere(static fn (Builder $settled): Builder => $settled->whereNotNull('settlement')->where('settlement', '<>', ReferralSettlement::Rewarded->value));
            }
        });
    }

    /**
     * The answers for some referrals, in their order.
     *
     * @param  list<Referral>  $referrals  The referrals.
     * @param  Caller  $caller  Who is asking.
     * @return list<Answer>
     */
    private function answers(array $referrals, Caller $caller): array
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
