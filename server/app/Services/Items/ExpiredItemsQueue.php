<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Queues\QueueReader;
use App\Enums\Items\RecurringItemState;
use App\Enums\Queues\QueueRecordType;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\MembershipFacts;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use Illuminate\Database\Eloquent\Builder;

/**
 * The items of the queue of expired items (docs/design.md QUE-3, SVC-6, SVC-8, P13): each holding of an
 * extra item with a unit that has expired, or ended as its member asked, while its unit has not been
 * found empty, since something of the holder's may still be in the unit. It is about the holder, since the
 * day after its grace ran out, or after its last paid day for one ended as asked. It leaves the queue when
 * an admin finds the unit empty, or when it is paid for again and is active. A holding with no unit, or
 * whose take was undone, is never an item. Nothing is stored to say a holding is in the queue.
 */
final readonly class ExpiredItemsQueue implements QueueReader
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
     * Every holding expired or ended with its unit not found empty.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $items = [];
        foreach ($this->holdingUnits()->orderBy('id')->get()->chunk(200) as $chunk) {
            /** @var list<RecurringItem> $holdings */
            $holdings = array_values($chunk->all());
            array_push($items, ...$this->factsOf($holdings));
        }

        return $items;
    }

    /**
     * How many holdings are expired or ended with their unit not found empty.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * One holding, while it is expired or ended with its unit not found empty.
     *
     * @param  PublicId  $recordId  The holding's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        /** @var list<RecurringItem> $holdings */
        $holdings = array_values($this->holdingUnits()->where('public_id', $recordId->value)->get()->all());

        return $this->factsOf($holdings)[0] ?? null;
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
     * The items of those of some holdings that have expired or ended today.
     *
     * @param  list<RecurringItem>  $holdings  The holdings, each holding its unit.
     * @return list<QueueFact>
     */
    private function factsOf(array $holdings): array
    {
        $today = $this->days->today();
        $items = [];
        foreach ($this->reader->views($holdings) as $view) {
            $state = $view->stateOn($today);
            if ($state !== RecurringItemState::Expired && $state !== RecurringItemState::Ended) {
                continue;
            }
            $items[] = new QueueFact(QueueRecordType::RecurringItem, $view->holding->publicId(), $view->holder, $this->since($view, $state));
        }

        return $items;
    }

    /**
     * Since when a holding has been in the queue: the start of the day after its grace for one expired, of
     * the day after its last paid day for one ended as asked, and the moment ending was asked for one asked
     * to end before anything was paid.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  RecurringItemState  $state  Where it stands today, expired or ended.
     */
    private function since(RecurringItemView $view, RecurringItemState $state): \DateTimeImmutable
    {
        $paidThrough = $view->facts->paidThrough;
        if ($paidThrough === null) {
            return ($view->holding->ending_asked_at ?? $view->holding->created_at)->toDateTimeImmutable();
        }
        $lastDay = $state === RecurringItemState::Expired ? MembershipFacts::addDays($paidThrough, $view->facts->graceDays) : $paidThrough;

        return $this->days->momentOf($lastDay)->modify('+1 microsecond');
    }
}
