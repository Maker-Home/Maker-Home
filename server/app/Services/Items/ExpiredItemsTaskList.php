<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Services\Memberships\MembershipDays;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\UnitToClearDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The tasks of the list of expired items (docs/design.md QUE-3, SVC-6, SVC-8, SVC-15, P13): each holding of
 * an extra item with a unit past its clear-by day, the holding expired or ended and the unit not yet
 * confirmed empty, since something of the holder's may still be in the unit. It is about the holder, since
 * the day after the clear-by day, and says the unit, where it is and that day. It leaves the task list when an
 * admin confirms the unit empty, or when it is paid for again and is active. A holding with no unit, or whose
 * take was undone, is never an item. Nothing is stored to say a holding is in the task list.
 */
final readonly class ExpiredItemsTaskList implements TaskListReader
{
    /**
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  MembershipDays  $days  Today, and the moment a day ends.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private MembershipDays $days,
    ) {}

    /**
     * Every holding whose unit is past its clear-by day.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $items = [];
        foreach ($this->holdingUnits()->orderBy('id')->get()->chunk(200) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            array_push($items, ...$this->getDetails($holdings));
        }

        return $items;
    }

    /**
     * How many holdings have a unit past its clear-by day.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One holding, while its unit is past its clear-by day.
     *
     * @param  PublicId  $recordId  The holding's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        /** @var list<RecurringItem> $holdings */
        $holdings = array_values($this->holdingUnits()->where('public_id', $recordId->value)->get()->all());

        return $this->getDetails($holdings)[0] ?? null;
    }

    /**
     * The holdings that hold their unit: with a unit, not undone and not found empty.
     *
     * @return Builder<RecurringItem>
     */
    private function holdingUnits(): Builder
    {
        return RecurringItem::query()
            ->whereNotNull('item_unit_id')
            ->whereNull('undone_at')
            ->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'));
    }

    /**
     * The items of those of some holdings whose unit is past its clear-by day today.
     *
     * @param  list<RecurringItem>  $holdings  The holdings, each holding its unit.
     * @return list<TaskDetails>
     */
    private function getDetails(array $holdings): array
    {
        $today = $this->days->today();
        $items = [];
        foreach ($this->reader->views($holdings) as $view) {
            $clearBy = $view->details->clearBy($today);
            if ($clearBy === null || $view->unit === null || $today <= $clearBy) {
                continue;
            }
            $items[] = new TaskDetails(
                TaskRecordType::RecurringItem,
                $view->holding->publicId(),
                $view->holder,
                $this->days->momentOf($clearBy)->modify('+1 microsecond'),
                unitToClear: new UnitToClearDetails($view->unit->number, $view->unit->location, $clearBy),
            );
        }

        return $items;
    }
}
