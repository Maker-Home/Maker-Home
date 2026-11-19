<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Blocks from registering as they stand (docs/design.md EVT-21): one by its id, those waiting, and the
 * pages of a list, the newest made first. It writes nothing.
 */
final readonly class RegistrationBlockRecords
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  CursorPager  $pager  Pages a list.
     * @param  PersonViews  $views  Whose names a caller may see.
     */
    public function __construct(
        private CursorPager $pager,
        private PersonViews $views,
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
     * anyone's. A block whose person the caller may not name is left out before the page is cut, so
     * neither a count nor an empty page tells of it.
     *
     * @param  list<RegistrationBlockStatus>  $statuses  Only blocks in one of these statuses; none for any.
     * @param  ?int  $personKey  Only this person's, by their row key; null for anyone's.
     * @param  \DateTimeImmutable  $at  The moment the statuses are read at.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who is asking.
     * @return Page<RegistrationBlock>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(array $statuses, ?int $personKey, \DateTimeImmutable $at, PageRequest $page, Caller $caller): Page|Refusal
    {
        $query = RegistrationBlock::query()->orderByDesc('id');
        if ($personKey !== null) {
            $query->where('person_id', $personKey);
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

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<RegistrationBlock>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
