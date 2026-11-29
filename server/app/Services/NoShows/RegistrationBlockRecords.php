<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\People\PersonRecords;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Blocks from registering as they stand (docs/design.md EVT-21, ADM-1): one by its id, those waiting, and the
 * pages of a list, the newest made first, with a block's place in it. It writes nothing.
 */
final readonly class RegistrationBlockRecords
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  CursorPager  $pager  Pages a list.
     * @param  PersonViews  $views  Whose names a caller may see.
     * @param  PersonRecords  $people  The person a list is kept to.
     */
    public function __construct(
        private CursorPager $pager,
        private PersonViews $views,
        private PersonRecords $people,
    ) {}

    /**
     * A block by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?RegistrationBlock
    {
        return RegistrationBlock::query()->where('public_id', $publicId)->first();
    }

    /**
     * The query of every block waiting, the oldest made first.
     *
     * @return Builder<RegistrationBlock>
     */
    public function pending(): Builder
    {
        return RegistrationBlock::query()->where('state', RegistrationBlockState::Pending->value)->orderBy('created_at')->orderBy('id');
    }

    /**
     * One page of blocks, the newest made first, of some statuses at a moment or any, of one person or
     * anyone's ({@see listQuery()}). A person named who is on no record has no block, and the page is empty.
     *
     * @param  list<RegistrationBlockStatus>  $statuses  Only blocks in one of these statuses; none for any.
     * @param  ?string  $personId  Only this person's, by their public id; null for anyone's.
     * @param  \DateTimeImmutable  $at  The moment the statuses are read at.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who is asking.
     * @return Page<RegistrationBlock>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(array $statuses, ?string $personId, \DateTimeImmutable $at, PageRequest $page, Caller $caller): Page|Refusal
    {
        $query = $this->listQuery($statuses, $personId, $at, $caller);
        if ($query === null) {
            return Page::empty($page);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<RegistrationBlock>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A block's place in the list as {@see Page()} gives it to the caller, from the same query: the blocks on
     * either side, its place and the total. A block the filters do not keep, or whose person the caller may
     * not name, holds its place and is not in the list. A person named who is on no record has no block.
     *
     * @param  list<RegistrationBlockStatus>  $statuses  Only blocks in one of these statuses; none for any.
     * @param  ?string  $personId  Only this person's, by their public id; null for anyone's.
     * @param  \DateTimeImmutable  $at  The moment the statuses are read at.
     * @param  Caller  $caller  Who is asking.
     * @param  RegistrationBlock  $block  The block.
     * @return Neighbors<RegistrationBlock>
     */
    public function neighbors(array $statuses, ?string $personId, \DateTimeImmutable $at, Caller $caller, RegistrationBlock $block): Neighbors
    {
        $query = $this->listQuery($statuses, $personId, $at, $caller);
        if ($query === null) {
            return Neighbors::none();
        }

        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $query;

        /** @var Neighbors<RegistrationBlock> */
        return $this->pager->neighbors($stepped, $block);
    }

    /**
     * The list of blocks as the caller is given it, the one query its page and a block's place in it are read
     * from: the newest made first, of some statuses at a moment or any, of one person or anyone's. Its sight
     * is here and nowhere else: a block whose person the caller may not name is left out before the page is
     * cut, so neither a count, an empty page nor a neighbor tells of it.
     *
     * @param  list<RegistrationBlockStatus>  $statuses  Only blocks in one of these statuses; none for any.
     * @param  ?string  $personId  Only this person's, by their public id; null for anyone's.
     * @param  \DateTimeImmutable  $at  The moment the statuses are read at.
     * @param  Caller  $caller  Who is asking.
     * @return ?Builder<RegistrationBlock> Null where the person named is on no record, so the list holds nothing.
     */
    private function listQuery(array $statuses, ?string $personId, \DateTimeImmutable $at, Caller $caller): ?Builder
    {
        $query = RegistrationBlock::query()->orderByDesc('id');
        if ($personId !== null) {
            $person = $this->people->find($personId);
            if ($person === null) {
                return null;
            }
            $query->where('person_id', $person->id);
        }
        if ($statuses !== []) {
            $moment = $at->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
            $query->where(static function (Builder $any) use ($statuses, $moment): void {
                foreach ($statuses as $status) {
                    $any->orWhere(static function (Builder $one) use ($status, $moment): void {
                        match ($status) {
                            RegistrationBlockStatus::Pending => $one->where('state', RegistrationBlockState::Pending->value),
                            RegistrationBlockStatus::Declined => $one->where('state', RegistrationBlockState::Declined->value),
                            RegistrationBlockStatus::Withdrawn => $one->where('state', RegistrationBlockState::Withdrawn->value),
                            RegistrationBlockStatus::Active => $one->where('state', RegistrationBlockState::Approved->value)->where('ends_at', '>', $moment),
                            RegistrationBlockStatus::Ended => $one->where('state', RegistrationBlockState::Approved->value)->where('ends_at', '<=', $moment),
                        };
                    });
                }
            });
        }
        $people = array_values(Person::query()->whereIn('id', (clone $query)->reorder()->select('person_id'))->orderBy('id')->get()->all());
        $query->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $this->views->nameable($people, $caller)));

        return $query;
    }
}
