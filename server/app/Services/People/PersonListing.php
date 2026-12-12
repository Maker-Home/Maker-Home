<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Memberships\Standing;
use App\Enums\People\ContactPointType;
use App\Enums\People\SavedMethodFilter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Billing\ChargeableMethods;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\StandingCandidates;
use App\Services\Registrations\ComingRegistrations;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\SectionPager;
use App\Support\People\PersonFilter;
use App\Support\People\PossibleDuplicate;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The roll of people and the lists drawn from it (docs/design.md ADM-1, API-5, MEM-14, SEC-48): people
 * who stand, filtered and ordered as asked, paged by a sealed cursor. A person merged into another is on
 * no list.
 *
 * Every filter is a condition of the query: whether a person has a coming registration is one, as
 * {@see ComingRegistrations} says what one is, and so are whether they are registered for a class of a
 * course and whether they completed one, and being suspended now. Any other standing is derived when
 * asked (MEM-6), and so is who is in an instructor's set of students, which reads standing: such a list
 * asks the one function that decides it of every candidate before its page, {@see StandingCandidates::BATCH}
 * at a time, the candidates of a standing as {@see StandingCandidates} narrows them, and keeps the row
 * keys it keeps as a condition of the query. So every page but the last is full, and the list is placed
 * and counted as any other (API-5). The possible duplicates of a person are at most
 * {@see MOST_DUPLICATES}, paged in memory.
 */
final readonly class PersonListing
{
    /** The most possible duplicates of one person that are listed. */
    public const int MOST_DUPLICATES = 200;

    /**
     * @param  CursorPager  $pager  Seals and opens cursors.
     * @param  SectionPager  $sections  Pages a list held in memory.
     * @param  MembershipStatuses  $standings  Where a person stands now.
     * @param  PossibleDuplicates  $duplicates  Whom a person looks like.
     * @param  SuspensionRepository  $suspensions  Who is suspended now.
     * @param  ClockInterface  $clock  Now, for who is suspended.
     * @param  ChargeableMethods  $chargeable  Whose saved payment method can be charged, and whose is at a plugin not offered at checkout.
     * @param  MembershipPlans  $plans  Which memberships are on a plan today.
     * @param  CertificationHoldings  $holdings  Who holds every certification required to enter.
     * @param  ComingRegistrations  $coming  Who holds a coming registration.
     * @param  StandingCandidates  $candidates  The people a standing could hold for.
     */
    public function __construct(
        private CursorPager $pager,
        private SectionPager $sections,
        private MembershipStatuses $standings,
        private PossibleDuplicates $duplicates,
        private SuspensionRepository $suspensions,
        private ClockInterface $clock,
        private ChargeableMethods $chargeable,
        private MembershipPlans $plans,
        private CertificationHoldings $holdings,
        private ComingRegistrations $coming,
        private StandingCandidates $candidates,
    ) {}

    /**
     * One page of the people a filter keeps.
     *
     * @param  PersonFilter  $filter  Which people, in what order.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?\DateTimeImmutable  $at  The moment a standing is judged at, so the rows can show where each stands at the same one; now when null.
     * @return Page<Person>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PersonFilter $filter, PageRequest $page, ?\DateTimeImmutable $at = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listed($filter, $at);

        /** @var Page<Person>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a person stands in the list a filter keeps (docs/design.md ADM-1, R526): the people on either
     * side, their place and the total, placed by their own name or moment made whether or not the filter
     * keeps them now.
     *
     * @param  PersonFilter  $filter  Which people, in what order.
     * @param  Person  $person  The person.
     * @return Neighbors<Person>
     */
    public function neighbors(PersonFilter $filter, Person $person): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listed($filter);

        /** @var Neighbors<Person> */
        return $this->pager->neighbors($query, $person);
    }

    /**
     * One page of the people a person looks like, of those a caller may be given: the others are left
     * out before the page is cut, so a page is never short for them and no cursor is left for them
     * (R129, API-5).
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Person>): list<Person>  $given  The candidates that may be given to the caller, asked of them all at once.
     * @return Page<PossibleDuplicate>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function duplicates(Person $person, PageRequest $page, \Closure $given): Page|Refusal
    {
        $found = $this->duplicates->list($person, self::MOST_DUPLICATES);
        $kept = array_flip(array_map(static fn (Person $candidate): int => $candidate->id, $given(array_map(static fn (PossibleDuplicate $duplicate): Person => $duplicate->person, $found))));
        $candidates = array_values(array_filter($found, static fn (PossibleDuplicate $duplicate): bool => isset($kept[$duplicate->person->id])));

        /** @var Page<PossibleDuplicate>|Refusal */
        return $this->sections->page([$candidates], $page);
    }

    /**
     * The query of people a filter keeps, but for its standing, ordered by its sort and then by row key, so
     * the order is total. The people's report reads its rows through it (docs/design.md REP-3), so a view
     * of the list keeps to what the list does.
     *
     * @param  PersonFilter  $filter  The filter.
     * @return Builder<Person>
     */
    public function query(PersonFilter $filter): Builder
    {
        $query = Person::query()->whereNull('merged_into_person_id');
        foreach ($filter->words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $query->where(static function (Builder $inner) use ($pattern, $filter): void {
                $inner->where('display_name', 'ilike', $pattern);
                if ($filter->searchesProfile) {
                    $inner->orWhere('legal_name', 'ilike', $pattern);
                    // An address finds a person by the address they sign in with and by a separate one for messages (MEM-21).
                    $inner->orWhereIn('id', ContactPoint::query()->select('person_id')
                        ->where('type', ContactPointType::Email->value)
                        ->where(static fn (Builder $marked): Builder => $marked->where('for_messages', true)->orWhere('for_sign_in', true))
                        ->where('value', 'ilike', $pattern));
                }
            });
        }
        if ($filter->planId !== null) {
            $query->whereIn('id', $this->plans->whereOnPlanNow(Membership::query()->select('person_id'), Plan::query()->select('id')->where('public_id', $filter->planId)));
        }
        if ($filter->suspended !== null) {
            $query->whereIn('id', $this->suspensions->querySuspendedPeopleAt(CarbonImmutable::instance($this->clock->now())), 'and', ! $filter->suspended);
        }
        if ($filter->hasSignIn !== null) {
            $query->whereIn('id', ContactPoint::query()->select('person_id')->where('for_sign_in', true), 'and', ! $filter->hasSignIn);
        }
        if ($filter->savedMethod !== null) {
            match ($filter->savedMethod) {
                SavedMethodFilter::None => $query->whereNotIn('id', $this->chargeable->holders()),
                SavedMethodFilter::Chargeable => $query->whereIn('id', $this->chargeable->holders()),
                SavedMethodFilter::NotOfferedAtCheckout => $query->whereIn('id', $this->chargeable->holdersNotOffered()),
            };
        }
        if ($filter->holdsCertificationsToEnter !== null) {
            $query->whereIn('id', $this->holdings->holdersOfEveryRequiredToEnter(), 'and', ! $filter->holdsCertificationsToEnter);
        }
        if ($filter->hasComingRegistration !== null) {
            $query->whereIn('id', $this->coming->holders(), 'and', ! $filter->hasComingRegistration);
        }
        if ($filter->among !== null) {
            $query->whereIn('id', $filter->among->candidates);
        }
        if ($filter->registered !== null) {
            $query->whereIn('id', $filter->registered);
        }
        if ($filter->completed !== null) {
            $query->whereIn('id', $filter->completed);
        }
        if ($filter->notCompleted !== null) {
            $query->whereNotIn('id', $filter->notCompleted);
        }
        $direction = $filter->sort->isDescending() ? 'desc' : 'asc';

        return $query->orderBy($filter->sort->column(), $direction)->orderBy('id', $direction);
    }

    /**
     * The query of the people a list by a filter gives, ordered as {@see query()} orders it: with its
     * standing, whether a first term waits (MEM-24) and its set of students as conditions too. Suspended is a condition of its own. Any other
     * standing, and a set whose rule reads standing, are asked of every candidate the rest of the filter
     * keeps, {@see StandingCandidates::BATCH} at a time in row-key order, and the row keys they keep are
     * the condition, so the query holds exactly the people the list gives. The candidates and where each
     * stands are of one moment.
     *
     * @param  PersonFilter  $filter  The filter.
     * @param  ?\DateTimeImmutable  $at  The moment a standing is judged at; now when null.
     * @return Builder<Person>
     */
    private function listed(PersonFilter $filter, ?\DateTimeImmutable $at = null): Builder
    {
        $query = $this->query($filter);
        $now = CarbonImmutable::instance($at ?? $this->clock->now());
        $standing = $filter->standing;
        if ($standing === Standing::Suspended) {
            $query->whereIn('id', $this->suspensions->querySuspendedPeopleAt($now));
            $standing = null;
        }
        $among = $filter->among;
        $waits = $filter->firstTermWaits;
        if ($standing === null && $waits === null && $among?->keep === null) {
            return $query;
        }
        $candidates = (clone $query)->reorder()->select('id');
        if ($standing !== null) {
            $candidates->whereIn('id', $this->candidates->people($standing, $now)->select('id'));
        }
        if ($waits === true) {
            // A first term that waits is a span with no end, which the candidates of good standing take in (MEM-24).
            $candidates->whereIn('id', $this->candidates->people(Standing::Good, $now)->select('id'));
        }
        $kept = [];
        $after = 0;
        do {
            /** @var list<Person> $batch */
            $batch = array_values((clone $candidates)->where('id', '>', $after)->orderBy('id')->limit(StandingCandidates::BATCH)->get()->all());
            if ($batch === []) {
                break;
            }
            $after = $batch[count($batch) - 1]->id;
            $standings = $standing === null && $waits === null ? [] : $this->standings->getPersonStatusesAt($batch, $now);
            $standingKept = array_values(array_filter($batch, static fn (Person $person): bool => ($standing === null || ($standings[$person->id] ?? null)?->standing === $standing)
                && ($waits === null || ($standings[$person->id] ?? null)?->firstTermWaits === $waits)));
            foreach ($among === null ? $standingKept : $among->kept($standingKept) as $person) {
                $kept[] = $person->id;
            }
        } while (count($batch) === StandingCandidates::BATCH);

        return $query->whereRaw('id = any(?::bigint[])', ['{'.implode(',', $kept).'}']);
    }
}
