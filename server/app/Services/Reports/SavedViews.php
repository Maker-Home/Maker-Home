<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Reports\SavedView;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Saved views (docs/design.md REP-3): one person's named sets of a report's own parameters, with a
 * group and an order, written through the audit path in the caller's transaction. A view's parameters,
 * group and order are checked against its report as a run's are, and its name is its own among the
 * person's views of that report. A view is shared with everyone who may open its report's list unless
 * its maker turns that off, and only its maker changes or removes it. A schedule made from a view holds a
 * copy of its parameters, group and order, so changing or removing the view changes nothing a schedule
 * sends.
 *
 * Until the migration that adds a view's order and sharing has run ({@see ReportOrderColumns}), a view
 * is saved and changed without either and is its maker's alone, as before views were shared.
 */
final readonly class SavedViews
{
    /** The most views one page reads. */
    public const int SCAN_LIMIT = 1000;

    /** The fewest views read at once. */
    private const int SMALLEST_BATCH = 100;

    /**
     * @param  CursorPager  $pager  Pages a person's views.
     * @param  ReportDefinitions  $definitions  The catalogue, for whom a view may be shared with.
     * @param  ReportOrderColumns  $columns  Whether a view keeps its order and sharing yet.
     */
    public function __construct(
        private CursorPager $pager,
        private ReportDefinitions $definitions,
        private ReportOrderColumns $columns,
    ) {}

    /**
     * Save a view.
     *
     * @param  Person  $person  Whose it is.
     * @param  ReportDefinition  $definition  The report.
     * @param  string  $name  Its name.
     * @param  ?string  $groupBy  The column its rows are grouped by.
     * @param  array<string, string>  $parameters  The report's own parameters.
     * @param  ?string  $sort  The order of its report's list; null for the list's own.
     * @param  bool  $shared  Whether its maker shares it.
     * @return SavedView|Refusal `malformed` for parameters, a group or an order the report does not take,
     *                           or `savedViewNameTaken` for a name the person has for that report already.
     */
    public function create(Person $person, ReportDefinition $definition, string $name, ?string $groupBy, array $parameters, ?string $sort = null, bool $shared = true): SavedView|Refusal
    {
        $faults = self::faults($definition, $groupBy, $parameters, $sort);
        if ($faults !== null) {
            return $faults;
        }
        if ($this->nameTaken($person->id, $definition->key(), $name, null)) {
            return self::nameTakenRefusal();
        }

        $view = SavedView::query()->create([
            'person_id' => $person->id,
            'report_key' => $definition->key(),
            'name' => $name,
            'group_by' => $groupBy,
            'parameters' => (object) $parameters,
            ...($this->columns->areThere() ? ['sort' => $sort, 'shared' => $shared] : []),
        ]);

        return $view->shareWith($definition->permissions()[0]);
    }

    /**
     * Change what a view holds: only what is given changes.
     *
     * @param  SavedView  $view  The view.
     * @param  ReportDefinition  $definition  Its report.
     * @param  ?string  $name  A new name; null to keep it.
     * @param  bool  $changesGroup  Whether the group is given, null for none.
     * @param  ?string  $groupBy  The new group.
     * @param  ?array<string, string>  $parameters  The new parameters, whole; null to keep them.
     * @param  bool  $changesSort  Whether the order is given, null for the list's own.
     * @param  ?string  $sort  The new order.
     * @param  ?bool  $shared  Whether its maker now shares it; null to keep it.
     * @return SavedView|Refusal As {@see create()}.
     */
    public function change(SavedView $view, ReportDefinition $definition, ?string $name, bool $changesGroup, ?string $groupBy, ?array $parameters, bool $changesSort = false, ?string $sort = null, ?bool $shared = null): SavedView|Refusal
    {
        $groupBy = $changesGroup ? $groupBy : $view->group_by;
        $parameters ??= $view->parameters;
        $sort = $changesSort ? $sort : $view->sort;
        $faults = self::faults($definition, $groupBy, $parameters, $sort);
        if ($faults !== null) {
            return $faults;
        }
        if ($name !== null && $this->nameTaken($view->person_id, $view->report_key, $name, $view->id)) {
            return self::nameTakenRefusal();
        }
        $view->fill(['name' => $name ?? $view->name, 'group_by' => $groupBy, 'parameters' => (object) $parameters]);
        if ($this->columns->areThere()) {
            $view->fill(['sort' => $sort, 'shared' => $shared ?? $view->shared]);
        }
        $view->save();

        return $view->shareWith($definition->permissions()[0]);
    }

    /**
     * Remove a view. A schedule made from it goes on sending the copy it holds.
     *
     * @param  SavedView  $view  The view.
     */
    public function remove(SavedView $view): void
    {
        $view->delete();
    }

    /**
     * The person a caller is, as they stand; null for a key alone.
     *
     * @param  Caller  $caller  Who calls.
     */
    public function personOf(Caller $caller): ?Person
    {
        return $caller->personId === null ? null : Person::query()->where('public_id', $caller->personId->value)->whereNull('merged_into_person_id')->first();
    }

    /**
     * The view an id names; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?SavedView
    {
        return SavedView::query()->where('public_id', $publicId)->first();
    }

    /**
     * The view an id names, with whom it may be shared set on it; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function findShared(string $publicId): ?SavedView
    {
        $view = $this->find($publicId);

        return $view?->shareWith($this->definitions->find($view->report_key)?->permissions()[0]);
    }

    /**
     * One page of the views a person is given, of every report or of one, the oldest first: their own,
     * and unless only their own are asked, the views other people share of the reports given, each with
     * whom it may be shared set on it. Where the caller is given only some of them, the views are read in
     * batches, in order, keeping those given, until the page is full or {@see SCAN_LIMIT} are read, as a
     * list whose rows are kept to a caller is read, so a view left out leaves no gap in a page that would
     * tell it is there; the cursor goes on after the last one read.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page.
     * @param  ?string  $reportKey  Only the views of this report; null for every report.
     * @param  list<string>  $sharedOf  The keys of the reports whose shared views are given: those whose
     *                                  list the caller may open. Empty for their own alone.
     * @param  ?\Closure(SavedView): bool  $given  Whether the caller is given a view read; null for every one.
     * @return Page<SavedView>|Refusal `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page, ?string $reportKey = null, array $sharedOf = [], ?\Closure $given = null): Page|Refusal
    {
        $query = SavedView::query()->orderBy('id');
        if ($sharedOf === [] || ! $this->columns->areThere()) {
            $query->where('person_id', $person->id);
        } else {
            $query->where(static fn (Builder $given): Builder => $given->where('person_id', $person->id)
                ->orWhere(static fn (Builder $shared): Builder => $shared->where('shared', true)->whereIn('report_key', $sharedOf)));
        }
        if ($reportKey !== null) {
            $query->where('report_key', $reportKey);
        }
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
            $chunk = min(self::SCAN_LIMIT - $read, max($page->limit, self::SMALLEST_BATCH));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<SavedView> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            foreach ($rows as $index => $view) {
                $view = $view->shareWith($this->definitions->find($view->report_key)?->permissions()[0]);
                if ($given !== null && ! $given($view)) {
                    continue;
                }
                $kept[] = $view;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $view)));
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

    /**
     * Move the views of one person to another, for a merge (MEM-14). A view whose name the person kept
     * has for its report already is kept under its name with the merged person's id after it.
     *
     * @param  int  $fromPersonKey  The person merged away.
     * @param  int  $toPersonKey  The person kept.
     */
    public function movePerson(int $fromPersonKey, int $toPersonKey): void
    {
        foreach (SavedView::query()->where('person_id', $fromPersonKey)->orderBy('id')->get() as $view) {
            $name = $this->nameTaken($toPersonKey, $view->report_key, $view->name, null) ? $view->name.' ('.$view->public_id.')' : $view->name;
            $view->fill(['person_id' => $toPersonKey, 'name' => $name]);
            $view->save();
        }
    }

    /**
     * What is wrong with a view's group, parameters and order for its report; null for nothing.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ?string  $groupBy  The group.
     * @param  array<string, string>  $parameters  The parameters.
     * @param  ?string  $sort  The order.
     */
    private static function faults(ReportDefinition $definition, ?string $groupBy, array $parameters, ?string $sort): ?Refusal
    {
        $faults = ReportEngine::parameterFaults($definition, $parameters);
        $sortFault = ReportEngine::sortFault($definition, $sort);
        if ($sortFault !== null) {
            $faults['sort'] = $sortFault;
        }
        if ($groupBy !== null && ! in_array($groupBy, array_map(static fn (ReportColumn $column): ?string => $column->totaled ? null : $column->key, $definition->columns()), true)) {
            $faults['groupBy'] = 'A view is grouped by one of the report\'s columns that is not added up.';
        }

        return $faults === [] ? null : StandardRefusals::malformed($faults, 'A saved view is checked against its report; fields names what is at fault.');
    }

    /**
     * Whether a person has a view of a report under a name, other than one.
     *
     * @param  int  $personKey  The person.
     * @param  string  $reportKey  The report.
     * @param  string  $name  The name.
     * @param  ?int  $except  A view to leave out.
     */
    private function nameTaken(int $personKey, string $reportKey, string $name, ?int $except): bool
    {
        $query = SavedView::query()->where('person_id', $personKey)->where('report_key', $reportKey)->where('name', $name);
        if ($except !== null) {
            $query->whereKeyNot($except);
        }

        return $query->exists();
    }

    /**
     * The refusal of a name taken.
     */
    private static function nameTakenRefusal(): Refusal
    {
        return new Refusal(RefusalCode::SavedViewNameTaken, 'You have a saved view of this report with that name already.', 'A saved view\'s name is unique among one person\'s views of one report.', ['name' => 'Taken.']);
    }
}
