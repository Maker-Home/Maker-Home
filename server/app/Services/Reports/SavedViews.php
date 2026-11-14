<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Reports\ReportSchedule;
use App\Models\Reports\SavedView;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Saved views (docs/design.md REP-3): one person's named sets of a report's own parameters, written
 * through the audit path in the caller's transaction. A view's parameters and group are checked against
 * its report as a run's are, and its name is its own among the person's views of that report. A view a
 * schedule sends is not removed until the schedule is.
 */
final readonly class SavedViews
{
    /**
     * @param  CursorPager  $pager  Pages a person's views.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * Save a view.
     *
     * @param  Person  $person  Whose it is.
     * @param  ReportDefinition  $definition  The report.
     * @param  string  $name  Its name.
     * @param  ?string  $groupBy  The column its rows are grouped by.
     * @param  array<string, string>  $parameters  The report's own parameters.
     * @return SavedView|Refusal `malformed` for parameters or a group the report does not take, or
     *                           `savedViewNameTaken` for a name the person has for that report already.
     */
    public function create(Person $person, ReportDefinition $definition, string $name, ?string $groupBy, array $parameters): SavedView|Refusal
    {
        $faults = self::faults($definition, $groupBy, $parameters);
        if ($faults !== null) {
            return $faults;
        }
        if ($this->nameTaken($person->id, $definition->key(), $name, null)) {
            return self::nameTakenRefusal();
        }

        return SavedView::query()->create([
            'person_id' => $person->id,
            'report_key' => $definition->key(),
            'name' => $name,
            'group_by' => $groupBy,
            'parameters' => (object) $parameters,
        ]);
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
     * @return SavedView|Refusal As {@see create()}.
     */
    public function change(SavedView $view, ReportDefinition $definition, ?string $name, bool $changesGroup, ?string $groupBy, ?array $parameters): SavedView|Refusal
    {
        $groupBy = $changesGroup ? $groupBy : $view->group_by;
        $parameters ??= $view->parameters;
        $faults = self::faults($definition, $groupBy, $parameters);
        if ($faults !== null) {
            return $faults;
        }
        if ($name !== null && $this->nameTaken($view->person_id, $view->report_key, $name, $view->id)) {
            return self::nameTakenRefusal();
        }
        $view->fill(['name' => $name ?? $view->name, 'group_by' => $groupBy, 'parameters' => (object) $parameters]);
        $view->save();

        return $view;
    }

    /**
     * Remove a view.
     *
     * @param  SavedView  $view  The view.
     * @return true|Refusal `stillDependedOn` while a schedule sends it.
     */
    public function remove(SavedView $view): true|Refusal
    {
        if (ReportSchedule::query()->where('saved_view_id', $view->id)->exists()) {
            return new Refusal(RefusalCode::StillDependedOn, 'A schedule sends this view. Remove the schedule first.', 'A saved view a report schedule names is removed only once the schedule is.');
        }
        $view->delete();

        return true;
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
     * One page of a person's views, by report and name.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page.
     * @return Page<SavedView>|Refusal `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SavedView::query()->where('person_id', $person->id)->orderBy('id');

        /** @var Page<SavedView>|Refusal */
        return $this->pager->page($query, $page);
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
     * What is wrong with a view's group and parameters for its report; null for nothing.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ?string  $groupBy  The group.
     * @param  array<string, string>  $parameters  The parameters.
     */
    private static function faults(ReportDefinition $definition, ?string $groupBy, array $parameters): ?Refusal
    {
        $faults = ReportEngine::parameterFaults($definition, $parameters);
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
