<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\ChatAccounts;
use App\Contracts\People\PossibleDuplicates;
use App\Enums\People\ContactPointKind;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\Api\CursorPager;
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
 * Every filter but standing is a condition of the query. Standing is derived when asked (MEM-6), so a
 * list kept to one standing reads people in chunks and keeps those who stand so, until it has a page or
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
     * @param  ChatAccounts  $chatAccounts  Who has a chat account.
     * @param  PossibleDuplicates  $duplicates  Whom a person looks like.
     * @param  ClockInterface  $clock  Now, for who is suspended.
     */
    public function __construct(
        private CursorPager $pager,
        private SectionPager $sections,
        private MembershipStandings $standings,
        private ChatAccounts $chatAccounts,
        private PossibleDuplicates $duplicates,
        private ClockInterface $clock,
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
        if ($filter->standing === null) {
            /** @var Builder<Model> $any The pager takes any model's query. */
            $any = $query;

            /** @var Page<Person>|Refusal */
            return $this->pager->page($any, $page);
        }

        return $this->pageByStanding($query, $filter, $page);
    }

    /**
     * One page of the people a person looks like, by name.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PossibleDuplicate>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function duplicates(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Page<PossibleDuplicate>|Refusal */
        return $this->sections->page([$this->duplicates->of($person, self::MOST_DUPLICATES)], $page);
    }

    /**
     * The query of people a filter keeps, ordered by its sort and then by row key, so the order is total.
     *
     * @param  PersonFilter  $filter  The filter.
     * @return Builder<Person>
     */
    private function query(PersonFilter $filter): Builder
    {
        $query = Person::query()->whereNull('merged_into_person_id');
        foreach ($filter->words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $query->where(static function (Builder $inner) use ($pattern, $filter): void {
                $inner->where('name', 'ilike', $pattern);
                if ($filter->searchesEmail) {
                    $inner->orWhereIn('id', ContactPoint::query()->select('person_id')
                        ->where('kind', ContactPointKind::Email->value)->where('for_messages', true)->where('value', 'ilike', $pattern));
                }
            });
        }
        if ($filter->planId !== null) {
            $query->whereIn('id', Membership::query()->select('person_id')
                ->whereIn('plan_id', Plan::query()->select('id')->where('public_id', $filter->planId)));
        }
        if ($filter->suspended !== null) {
            $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
            $holding = Suspension::query()->select('person_id')->where('starts_at', '<=', $now)
                ->where(static function (Builder $inner) use ($now): void {
                    $inner->whereNull('ends_at')->orWhere('ends_at', '>', $now);
                });
            $query->whereIn('id', $holding, 'and', ! $filter->suspended);
        }
        if ($filter->hasSignIn !== null) {
            $query->whereIn('id', ContactPoint::query()->select('person_id')->where('for_sign_in', true), 'and', ! $filter->hasSignIn);
        }
        if ($filter->hasChatAccount !== null) {
            $query->whereIn('id', $this->chatAccounts->holders(), 'and', ! $filter->hasChatAccount);
        }
        $direction = $filter->sort->isDescending() ? 'desc' : 'asc';

        return $query->orderBy($filter->sort->column(), $direction)->orderBy('id', $direction);
    }

    /**
     * One page of a query's people who stand as the filter asks now.
     *
     * @param  Builder<Person>  $query  The query, filtered and ordered.
     * @param  PersonFilter  $filter  The filter, whose standing is set.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Person>|Refusal
     */
    private function pageByStanding(Builder $query, PersonFilter $filter, PageRequest $page): Page|Refusal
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
            foreach ($rows as $index => $person) {
                if ($this->standings->personNow($person)->standing !== $filter->standing) {
                    continue;
                }
                $kept[] = $person;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($paginator->getCursorForItem($person)));
                }
            }
            $next = $paginator->nextCursor();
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
