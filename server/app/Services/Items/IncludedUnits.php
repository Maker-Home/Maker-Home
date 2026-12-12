<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Certifications\GrantedCertifications;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Memberships\TermPlans;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Memberships\Standing;
use App\Models\Certifications\Certification;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Items\IncludedCover;
use App\Support\Items\IncludedWith;
use App\Support\Items\RecurringItemView;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one decider of the units of items included without charge (docs/design.md SVC-11, MEM-3, P5, P6):
 * which rows cover a person on a day, the room on each, how far a term given under one runs, and whether a
 * holding is included. Every other class asks it, and nothing it answers is stored. It writes nothing.
 *
 * Only a row still offered covers anyone. The rows that cover a person on a day are a list, tried in a
 * fixed order: the row of the plan of the membership that covers them that day, where their standing is
 * good, first; then the rows of the roles they hold, each by its id; then the rows of the certifications
 * they hold, each by its id. A person who is not in good standing that day is covered by no plan's row.
 * A role's row covers a person while they hold the role, everywhere or for one area, as the permissions
 * part reads a holding now ({@see RoleGrantReader::current()}), of a role still in use; a term given under it
 * runs no later than the day before the holding ends, where it has an end, and a holding that ends before
 * the day is over covers nothing that day. A certification's row covers a person while their holding of
 * it counts that day, current or due for renewal, as the certifications part reads it
 * ({@see GrantedCertifications}); a term given under it runs no later than the last day the holding is valid
 * as it stands. Room is counted for each row on its own, and the rows covering a person add up. A
 * role's or a certification's number is for the person who holds it: its room is its units less that
 * person's own holdings of the item under it, counted as a plan's are, with the same rules of a unit in
 * grace and of the units included earliest. A plan's number is for the membership as a whole, however many people it covers: its room is its
 * units less the holdings of the item, not undone and with their unit not found empty, given under the row
 * and the same membership, whoever on it holds them, that have a span under it covering that day, or
 * whose latest span is under it and are still within their item's grace. So a person who leaves the plan
 * keeps an included unit to the end of its term, and it counts against the membership until then; a unit
 * included and not yet covered again at the turn of a term keeps its place, so neither an older paid unit
 * of the same household nor a new take can take it; and a change of who pays for the household changes
 * nothing. Where a row has fewer units than are held under it, as when it was lowered, the holdings
 * included earliest under it keep theirs, by the moment each was first included under that row and then by
 * its id, whatever their due days: asked for a holding included under the row already, the room counts
 * only those included under it before it, and asked for one never under it, every holding under it, as
 * for a new take; a holding that left the row for another and comes back counts as one never under it.
 * The others are told once and are billed or end at their next due day. A holding asked
 * about tries the row it is under first, so one that row still covers stays under it and never takes
 * another row's unit from its holder.
 *
 * On a unit's due day the holder's membership is often in grace, since they share a billing day and the
 * renewal is paid later that day. A holding whose holder would have room once that renewal is paid (the
 * membership in grace on a plan whose row has room) waits for it: the billing schedule leaves it out, the
 * hourly job covers it once the renewal is paid, and an included one is not told. The wait ends with the
 * membership's grace, and at the latest the day before its own grace ends, so it is then billed, or told,
 * once, before it can expire. Only a plan's row waits: a role or a certification is not renewed by a
 * payment. A term given under a plan's row runs from its first day to the earlier of the last day of the
 * term it would pay for and the last day the membership is paid through. A holding is included where its
 * latest span names a row.
 *
 * Until the migration that adds the included units has run, no row covers anyone and no holding is
 * included ({@see IncludedUnitsTable}); until the one that adds a role and a certification to a row has,
 * only a plan's row covers anyone.
 */
final readonly class IncludedUnits
{
    /**
     * A holding whose latest span is under a row and, where one is bound, a membership, bound twice,
     * bound in that order, that is asked about on a day after that span, bound twice, within its item's
     * grace in days, and not asked to end.
     */
    private const string LATEST_IN_GRACE = 'recurring_items.ending_asked_at is null and exists (select 1 from recurring_item_periods latest where latest.recurring_item_id = recurring_items.id and latest.item_included_unit_id = ? and (?::bigint is null or latest.membership_id = ?::bigint) and latest.ends_on < ?::date and ?::date <= latest.ends_on + ?::integer and not exists (select 1 from recurring_item_periods later where later.recurring_item_id = latest.recurring_item_id and (later.ends_on > latest.ends_on or (later.ends_on = latest.ends_on and later.id > latest.id))))';

    /**
     * A holding first included under a row before a moment, or at it with a smaller id, bound in that
     * order: the row, the moment and the id.
     */
    private const string INCLUDED_BEFORE = '((select min(first.created_at) from recurring_item_periods first where first.recurring_item_id = recurring_items.id and first.item_included_unit_id = ?), recurring_items.id) < (?::timestamptz, ?::bigint)';

    /**
     * @param  MembershipStatuses  $standings  The membership that covers a person on a day, and their standing.
     * @param  TermPlans  $plans  The plan a membership is on, on a day.
     * @param  IncludedUnitsTable  $table  Whether the included units are there yet.
     * @param  RoleGrantReader  $roles  The roles a person holds now.
     * @param  GrantedCertifications  $certifications  The certifications a person holds that count on a day.
     * @param  MembershipDays  $days  The organization's day of a moment a role's holding ends at.
     */
    public function __construct(
        private MembershipStatuses $standings,
        private TermPlans $plans,
        private IncludedUnitsTable $table,
        private RoleGrantReader $roles,
        private GrantedCertifications $certifications,
        private MembershipDays $days,
    ) {}

    /**
     * Whether the included units are there yet: false while their migration is pending.
     */
    public function isThere(): bool
    {
        return $this->table->isThere();
    }

    /**
     * Whether a row may name a role or a certification yet: false while the migration that adds them is
     * pending.
     */
    public function takesRolesAndCertifications(): bool
    {
        return $this->table->takesRolesAndCertifications();
    }

    /**
     * The offered rows of each item's included units, each with the record it is included with, in the
     * order they were made. A row taken off that a term still names is left out: the holding's own answer
     * names it.
     *
     * @param  list<Item>  $items  The items.
     * @return array<int, list<IncludedWith>> By the items' row keys; an item with none has an empty list.
     */
    public function rowsOf(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[$item->id] = [];
        }
        if ($rows === [] || ! $this->table->isThere()) {
            return $rows;
        }
        $found = array_values(ItemIncludedUnit::query()->whereIn('item_id', array_keys($rows))->where('offered', true)->orderBy('id')->get()->all());
        foreach ($this->withRecords($found) as $with) {
            $rows[$with->row->item_id][] = $with;
        }

        return $rows;
    }

    /**
     * The rows of an item's included units that cover a person on a day, in the order they are tried: the
     * row of the plan of the membership that covers them, where their standing is good that day; then the
     * rows of the roles they hold, by id; then the rows of the certifications they hold that count, by id.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<IncludedCover>
     */
    public function covering(Item $item, Person $holder, string $day): array
    {
        if (! $item->numbered || ! $this->table->isThere()) {
            return [];
        }
        $plan = $this->planCover($item, $holder, $day);
        $covers = $plan === null ? [] : [$plan];
        if (! $this->table->takesRolesAndCertifications()) {
            return $covers;
        }

        return [...$covers, ...$this->roleCovers($item, $holder, $day), ...$this->certificationCovers($item, $holder, $day)];
    }

    /**
     * The first row that covers a person on a day with room for one more unit; null where none has room.
     * For a holding, the row its latest span is under is tried first, so a holding that row still covers
     * stays under it; the others follow in their order. Asked under the item's row lock, which every take
     * takes first, where a unit is to be given under it.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?RecurringItem  $for  The holding the room is asked for, which is not counted against itself
     *                               and, under a row it was included under already, is counted only
     *                               against those included under it before it; null for a new take.
     */
    public function roomFor(Item $item, Person $holder, string $day, ?RecurringItem $for = null): ?IncludedCover
    {
        $covers = $this->covering($item, $holder, $day);
        if ($for !== null && count($covers) > 1) {
            // A holding covered by the row it is under stays under it, so its room is asked there first.
            $under = RecurringItemPeriod::query()->where('recurring_item_id', $for->id)->orderByDesc('ends_on')->orderByDesc('id')->value('item_included_unit_id');
            usort($covers, static fn (IncludedCover $one, IncludedCover $other): int => ($other->with->row->id === $under) <=> ($one->with->row->id === $under));
        }
        foreach ($covers as $cover) {
            if ($cover->with->row->units - $this->heldUnderRow($item, $cover->with->row, $cover->membership, $cover->membership === null ? $holder : null, $day, $for) > 0) {
                return $cover;
            }
        }

        return null;
    }

    /**
     * Whether a holding is included: its latest span names a row of included units.
     *
     * @param  RecurringItemView  $view  The holding.
     */
    public function isIncluded(RecurringItemView $view): bool
    {
        return $view->facts->includedUnitKey !== null;
    }

    /**
     * What each included holding of some is included with: the row its latest span names, with its record,
     * whether or not that row is still offered.
     *
     * @param  list<RecurringItemView>  $views  The holdings.
     * @return array<int, IncludedWith> By the holdings' row keys; a holding that is not included is left out.
     */
    public function includedWith(array $views): array
    {
        $rowKeys = [];
        foreach ($views as $view) {
            if ($view->facts->includedUnitKey !== null) {
                $rowKeys[$view->holding->id] = $view->facts->includedUnitKey;
            }
        }
        if ($rowKeys === []) {
            return [];
        }
        $rows = [];
        foreach ($this->withRecords(array_values(ItemIncludedUnit::query()->whereIn('id', array_values(array_unique($rowKeys)))->orderBy('id')->get()->all())) as $with) {
            $rows[$with->row->id] = $with;
        }
        $answer = [];
        foreach ($rowKeys as $holdingKey => $rowKey) {
            if (isset($rows[$rowKey])) {
                $answer[$holdingKey] = $rows[$rowKey];
            }
        }

        return $answer;
    }

    /**
     * Whether the billing schedule leaves a holding due on a day out, to the included units: it is
     * included, which is never billed; its holder has room for it that day; or it waits for its holder's
     * renewal. The hourly job asks the same of it, through {@see roomFor()} and {@see waitsForRenewal()}.
     *
     * @param  RecurringItemView  $view  The holding, due that day.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function leftOutOfBilling(RecurringItemView $view, string $day): bool
    {
        if (! $view->item->numbered) {
            return false;
        }

        return $this->isIncluded($view) || $this->roomFor($view->item, $view->holder, $day, $view->holding) !== null || $this->waitsForRenewal($view, $day);
    }

    /**
     * Whether a holding due on a day waits for its holder's renewal: the membership that covers them that
     * day is in grace, on a plan whose offered row for the item would have room for it, and the day is
     * before the last day of the holding's own grace. Only a plan's row waits for a renewal. While it
     * waits, the billing schedule leaves it out and an included one is not told it is no longer included;
     * once the renewal is paid, the job covers it ({@see roomFor()}).
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function waitsForRenewal(RecurringItemView $view, string $day): bool
    {
        $graceEndsOn = $view->facts->graceEndsOn();
        if (! $view->item->numbered || ! $this->table->isThere() || $graceEndsOn === null || $day >= $graceEndsOn) {
            return false;
        }
        $standing = $this->standings->getStatusOnDate($view->holder, $day);
        if ($standing->standing !== Standing::Grace || $standing->membership === null) {
            return false;
        }
        $plan = $this->plans->getPlan($standing->membership, $day);
        $row = ItemIncludedUnit::query()->where('item_id', $view->item->id)->where('plan_id', $plan->id)->where('offered', true)->first();

        return $row !== null && $row->units - $this->heldUnderRow($view->item, $row, $standing->membership, null, $day, $view->holding) > 0;
    }

    /**
     * The row of the plan of the membership that covers a person on a day, where their standing is good
     * that day and the membership is paid through it; null for none.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  The person.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function planCover(Item $item, Person $holder, string $day): ?IncludedCover
    {
        $standing = $this->standings->getStatusOnDate($holder, $day);
        if ($standing->standing !== Standing::Good || $standing->membership === null) {
            return null;
        }
        $plan = $this->plans->getPlan($standing->membership, $day);
        $row = ItemIncludedUnit::query()->where('item_id', $item->id)->where('plan_id', $plan->id)->where('offered', true)->first();
        if ($row === null || ($standing->paidThrough !== null && $standing->paidThrough < $day)) {
            return null;
        }

        return new IncludedCover(new IncludedWith(IncludedUnitType::Plan, $row, $plan), $standing->membership, $standing->paidThrough);
    }

    /**
     * The rows of the roles a person holds now, everywhere or for one area, of roles in use, by id: each
     * bounded by the day before the latest end of their holdings of it, or by nothing where one has no
     * end, and left out where that day is before the day asked about.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<IncludedCover>
     */
    private function roleCovers(Item $item, Person $holder, string $day): array
    {
        $lastDays = [];
        foreach ($this->roles->current()->where('person_id', $holder->id)->orderBy('id')->get()->all() as $grant) {
            /** @var RoleGrant $grant */
            $last = $grant->ends_at === null ? null : self::dayBefore($this->days->dayOf($grant->ends_at));
            $lastDays[$grant->role_id] = array_key_exists($grant->role_id, $lastDays) && ($lastDays[$grant->role_id] === null || $last === null) ? null : max($last, $lastDays[$grant->role_id] ?? $last);
        }
        if ($lastDays === []) {
            return [];
        }
        $rows = ItemIncludedUnit::query()->where('item_id', $item->id)->where('offered', true)->whereIn('role_id', array_keys($lastDays))->orderBy('id')->get()->all();
        if ($rows === []) {
            return [];
        }
        /** @var array<int, Role> $roles */
        $roles = $this->roles->inUse()->whereIn('id', array_map(static fn (ItemIncludedUnit $row): int => $row->recordKey(), $rows))->get()->keyBy('id')->all();
        $covers = [];
        foreach ($rows as $row) {
            $last = $lastDays[$row->recordKey()];
            if (isset($roles[$row->recordKey()]) && ($last === null || $last >= $day)) {
                $covers[] = new IncludedCover(new IncludedWith(IncludedUnitType::Role, $row, $roles[$row->recordKey()]), null, $last);
            }
        }

        return $covers;
    }

    /**
     * The rows of the certifications a person holds that count on a day, by id, each bounded by the last
     * day the holding is valid as it stands.
     *
     * @param  Item  $item  The item.
     * @param  Person  $holder  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<IncludedCover>
     */
    private function certificationCovers(Item $item, Person $holder, string $day): array
    {
        $rows = ItemIncludedUnit::query()->where('item_id', $item->id)->where('offered', true)->whereNotNull('certification_id')->orderBy('id')->get()->all();
        if ($rows === []) {
            return [];
        }
        $counting = $this->certifications->listCounting($holder, array_values(array_unique(array_map(static fn (ItemIncludedUnit $row): int => $row->recordKey(), $rows))), $day);
        $records = $this->certifications->getByKeys(array_keys($counting));
        $covers = [];
        foreach ($rows as $row) {
            $key = $row->recordKey();
            if (array_key_exists($key, $counting) && isset($records[$key])) {
                $covers[] = new IncludedCover(new IncludedWith(IncludedUnitType::Certification, $row, $records[$key]), null, $counting[$key]);
            }
        }

        return $covers;
    }

    /**
     * How many units a row holds on a day: the holdings of its item, not undone and with their unit not
     * found empty, given under the row, that have a span under it covering that day, or whose latest span
     * is under it and that are within their item's grace that day and not asked to end. A plan's row
     * counts those given under the membership, whoever on it holds them; a role's or a certification's
     * row counts its holder's own. A holding asked about is not counted against itself, and where its
     * latest span is under this row, only those first included under it before it count; any other is
     * counted after every holding under it, as a new take is, though it was under the row once before.
     *
     * @param  Item  $item  The row's item, whose grace counts.
     * @param  ItemIncludedUnit  $row  The row.
     * @param  ?Membership  $membership  The membership, for a plan's row; null for any other.
     * @param  ?Person  $holder  The holder, for a role's or a certification's row; null for a plan's.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?RecurringItem  $for  The holding the room is asked for; null for a new take.
     */
    private function heldUnderRow(Item $item, ItemIncludedUnit $row, ?Membership $membership, ?Person $holder, string $day, ?RecurringItem $for): int
    {
        $query = RecurringItem::query()
            ->where('item_id', $row->item_id)
            ->whereNull('undone_at')
            ->whereNotIn('id', UnitRelease::query()->select('recurring_item_id'))
            ->when($holder !== null, static fn (Builder $own): Builder => $own->where('holder_person_id', $holder?->id))
            ->where(static fn (Builder $either): Builder => $either
                ->whereIn('id', RecurringItemPeriod::query()->select('recurring_item_id')
                    ->where('item_included_unit_id', $row->id)
                    ->when($membership !== null, static fn (Builder $under): Builder => $under->where('membership_id', $membership?->id))
                    ->where('starts_on', '<=', $day)
                    ->where('ends_on', '>=', $day))
                ->orWhereRaw(self::LATEST_IN_GRACE, [$row->id, $membership?->id, $membership?->id, $day, $day, $item->graceDays()]));
        if ($for !== null) {
            $query->whereKeyNot($for->id);
            // An earlier place under the row counts only while the holding is still under it: one that left for
            // another row and comes back is counted after every holding under it, as a new take is.
            $latestRow = RecurringItemPeriod::query()->where('recurring_item_id', $for->id)->orderByDesc('ends_on')->orderByDesc('id')->value('item_included_unit_id');
            $firstIncluded = $latestRow === $row->id ? RecurringItemPeriod::query()->where('recurring_item_id', $for->id)->where('item_included_unit_id', $row->id)->min('created_at') : null;
            if ($firstIncluded !== null) {
                $query->whereRaw(self::INCLUDED_BEFORE, [$row->id, (string) $firstIncluded, $for->id]);
            }
        }

        return $query->count();
    }

    /**
     * Rows read with the records they are included with, in the order given: a plan, a role or a
     * certification, retired or deleted ones too.
     *
     * @param  list<ItemIncludedUnit>  $rows  The rows.
     * @return list<IncludedWith>
     *
     * @throws \LogicException When a row names a record that is not there, which its reference never lets it.
     */
    private function withRecords(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row->type()->value][] = $row->recordKey();
        }
        $records = [
            IncludedUnitType::Plan->value => isset($keys[IncludedUnitType::Plan->value]) ? Plan::query()->whereIn('id', array_values(array_unique($keys[IncludedUnitType::Plan->value])))->get()->keyBy('id')->all() : [],
            IncludedUnitType::Role->value => isset($keys[IncludedUnitType::Role->value]) ? Role::query()->whereIn('id', array_values(array_unique($keys[IncludedUnitType::Role->value])))->get()->keyBy('id')->all() : [],
            IncludedUnitType::Certification->value => isset($keys[IncludedUnitType::Certification->value]) ? $this->certifications->getByKeys(array_values(array_unique($keys[IncludedUnitType::Certification->value]))) : [],
        ];

        return array_map(static function (ItemIncludedUnit $row) use ($records): IncludedWith {
            $record = $records[$row->type()->value][$row->recordKey()] ?? null;
            if (! $record instanceof Plan && ! $record instanceof Role && ! $record instanceof Certification) {
                throw new \LogicException('A row of included units names a record that is not there.');
            }

            return new IncludedWith($row->type(), $row, $record);
        }, $rows);
    }

    /**
     * The day before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function dayBefore(string $day): string
    {
        return CarbonImmutable::parse($day)->subDay()->format('Y-m-d');
    }
}
