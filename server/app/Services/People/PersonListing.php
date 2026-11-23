<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\Suspensions;
use App\Enums\People\ContactPointType;
use App\Enums\People\SavedMethodFilter;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Billing\ChargeableMethods;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipPlans;
use App\Services\Registrations\ComingRegistrations;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\JobQueue\SectionPager;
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
 * Every filter but standing, and an instructor's set of students, is a condition of the query: whether a
 * person has a coming registration is one, as {@see ComingRegistrations} says what one is, and so are
 * whether they are registered for a class of a course and whether they completed one. Standing is
 * derived when asked (MEM-6), and so is who is in such a set, which reads standing, so a
 * list kept to one standing or one such set reads people in chunks and keeps those who stand so, until it has a page or
 * has read {@see SCAN_LIMIT} people; it then gives the page it has, perhaps short, with a cursor to read
 * on from. The possible duplicates of a person are at most {@see MOST_DUPLICATES}, paged in memory.
 */
final readonly class PersonListing
{
    /** The most people one call reads to find a page kept to one standing. */
    public const int SCAN_LIMIT = 1000;

    /** The most possible duplicates of one person that are listed. */
    public const int MOST_DUPLICATES = 200;

    /**
     * @param  CursorPager  $pager  Seals and opens cursors.
     * @param  SectionPager  $sections  Pages a list held in memory.
     * @param  MembershipStandings  $standings  Where a person stands now.
     * @param  PossibleDuplicates  $duplicates  Whom a person looks like.
     * @param  Suspensions  $suspensions  Who is suspended now.
     * @param  ClockInterface  $clock  Now, for who is suspended.
     * @param  ChargeableMethods  $chargeable  Whose saved payment method can be charged, and whose is at a plugin not offered at checkout.
     * @param  MembershipPlans  $plans  Which memberships are on a plan today.
     * @param  CertificationHoldings  $holdings  Who holds every certification required to enter.
     * @param  ComingRegistrations  $coming  Who holds a coming registration.
     */
    public function __construct(
        private CursorPager $pager,
        private SectionPager $sections,
        private MembershipStandings $standings,
        private PossibleDuplicates $duplicates,
        private Suspensions $suspensions,
        private ClockInterface $clock,
        private ChargeableMethods $chargeable,
        private MembershipPlans $plans,
        private CertificationHoldings $holdings,
        private ComingRegistrations $coming,
    ) {}

    /**
     * One page of the people a filter keeps.
     *
     * @param  PersonFilter  $filter  Which people, in what order.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Person>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PersonFilter $filter, PageRequest $page): Page|Refusal
    {
        $query = $this->query($filter);
        if ($filter->standing === null && $filter->among?->keep === null) {
            /** @var Builder<Model> $any The pager takes any model's query. */
            $any = $query;

            /** @var Page<Person>|Refusal */
            return $this->pager->page($any, $page);
        }

        return $this->pageKept($query, $filter, $page);
    }

    /**
     * Where a person stands in the list a filter keeps (docs/design.md ADM-1, R526): the people on either
     * side, their place and the total, placed by their own name or moment made whether or not the filter
     * keeps them now. A list kept to one standing is walked each way under {@see SCAN_LIMIT}, as its page
     * is read, and answers no place and no total.
     *
     * @param  PersonFilter  $filter  Which people, in what order.
     * @param  Person  $person  The person.
     * @return Neighbors<Person>
     */
    public function neighbors(PersonFilter $filter, Person $person): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->query($filter);
        if ($filter->standing === null && $filter->among?->keep === null) {
            /** @var Neighbors<Person> */
            return $this->pager->neighbors($query, $person);
        }
        $standing = $filter->standing;
        $among = $filter->among;

        /** @var Neighbors<Person> */
        return $this->pager->neighborsKeptTo($query, $person, function (array $rows) use ($standing, $among): array {
            /** @var list<Person> $rows */
            $standings = $standing === null ? [] : $this->standings->peopleNow($rows);
            $kept = $standing === null ? $rows : array_values(array_filter($rows, static fn (Person $row): bool => ($standings[$row->id] ?? null) === $standing));

            return $among === null ? $kept : $among->kept($kept);
        }, self::SCAN_LIMIT);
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
        $found = $this->duplicates->of($person, self::MOST_DUPLICATES);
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
            $query->whereIn('id', $this->suspensions->suspendedPeopleAt(CarbonImmutable::instance($this->clock->now())), 'and', ! $filter->suspended);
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
     * One page of a query's people who stand as the filter asks now and are in the set it keeps to, each
     * worked out when asked for a chunk of rows at once.
     *
     * @param  Builder<Person>  $query  The query, filtered and ordered.
     * @param  PersonFilter  $filter  The filter, whose standing or set is one read when asked.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Person>|Refusal
     */
    private function pageKept(Builder $query, PersonFilter $filter, PageRequest $page): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->pager->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $kept = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($page->limit, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<Person> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $standings = $filter->standing === null ? [] : $this->standings->peopleNow($rows);
            $standingKept = $filter->standing === null ? $rows : array_values(array_filter($rows, static fn (Person $row): bool => ($standings[$row->id] ?? null) === $filter->standing));
            $inSet = array_flip(array_map(static fn (Person $row): int => $row->id, $filter->among === null ? $standingKept : $filter->among->kept($standingKept)));
            foreach ($rows as $index => $person) {
                if (! isset($inSet[$person->id])) {
                    continue;
                }
                $kept[] = $person;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $person)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new Page($kept, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new Page($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }
}
