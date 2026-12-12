<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Authorizer;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Reference;
use App\Http\Resources\Reports\SavedView;
use App\Http\Resources\Reports\SavedViewYours;
use App\Models\People\Person;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;

/**
 * Saved views as a caller is given them (docs/design.md REP-3, SEC-10, API-5). A view names its maker
 * whole, or not at all where the caller may not see the maker's name, and says whether the caller may
 * change it, as the permission function answers: only its maker may. A view holds filters and an order
 * on people's fields, so a caller is given each parameter and the order only where they may filter or
 * sort the list so themselves, holding for everyone what the report asks of a run given it
 * ({@see ReportEngine::permissionsAsked()}). A view of another person's that holds one the caller may
 * not use is not given to them at all ({@see givenTo()}), as the list's bar leaves out a view that asks
 * what the caller does not hold, so it never opens as a wider list than its name says; its maker is
 * given their own without it, and running it with it is refused as the list refuses it. A parameter or
 * an order the report no longer declares is given to nobody, and a view of a report no longer offered is
 * given with none of its parameters and no order.
 */
final readonly class SavedViewResources
{
    /**
     * @param  Authorizer  $permissions  Who may change a view, and what the caller holds for everyone.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ReportDefinitions  $definitions  Each view's report.
     * @param  ReportEngine  $engine  What a run with a parameter or an order asks.
     * @param  MembershipDays  $days  Today, so a view is read as a run of today is asked.
     */
    public function __construct(
        private Authorizer $permissions,
        private PersonMentions $mentions,
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
        private MembershipDays $days,
    ) {}

    /**
     * The answer for one view.
     *
     * @param  SavedViewRecord  $view  The view.
     * @param  Caller  $caller  Who is given it.
     */
    public function one(SavedViewRecord $view, Caller $caller): SavedView
    {
        return $this->of([$view], $caller)[0];
    }

    /**
     * Whether a caller is given a view read for them: one of their own, or one shared with the holders of
     * a list they hold its permission for, as the permission function answers, and then only where they
     * may use every parameter and the order it holds that its report still declares. The permissions
     * held are asked once for all the views it is asked of.
     *
     * @param  Caller  $caller  Who is given them.
     * @return \Closure(SavedViewRecord): bool
     */
    public function givenTo(Caller $caller): \Closure
    {
        $holds = $this->holds($caller);
        $today = $this->days->today();

        return function (SavedViewRecord $view) use ($caller, $holds, $today): bool {
            if ($this->permissions->checkRecord($caller, Permission::ReportsSavedViewMineView, $view) === true) {
                return true;
            }

            return $view->sharedPermission() !== null && $this->permissions->checkRecord($caller, $view->sharedPermission(), $view) === true
                && $this->given($view, $holds, $today)['whole'];
        };
    }

    /**
     * The answers for some views, in their order.
     *
     * @param  list<SavedViewRecord>  $views  The views.
     * @param  Caller  $caller  Who is given them.
     * @return list<SavedView>
     */
    public function of(array $views, Caller $caller): array
    {
        $makers = [];
        foreach (Person::query()->whereIn('id', array_values(array_unique(array_map(static fn (SavedViewRecord $view): int => $view->person_id, $views))))->get() as $person) {
            $makers[$person->id] = $person;
        }
        $shown = $this->mentions->givenTo($caller);
        $holds = $this->holds($caller);
        $today = $this->days->today();
        $resources = [];
        foreach ($views as $view) {
            $given = $this->given($view, $holds, $today);
            $maker = $makers[$view->person_id] ?? null;
            $resources[] = SavedView::of(
                $view,
                $given['parameters'],
                $given['sort'],
                $maker !== null && $shown($maker) ? Reference::of($maker) : null,
                new SavedViewYours(
                    $this->permissions->checkRecord($caller, Permission::ReportsSavedViewMineEdit, $view) === true,
                    $this->permissions->checkRecord($caller, Permission::ReportsSavedViewMineDelete, $view) === true,
                ),
            );
        }

        return $resources;
    }

    /**
     * What a change of a view takes from its caller (docs/design.md API-26): a write takes only what its caller
     * is given. The parameters sent replace those the caller is given, and every parameter stored that the
     * caller is not given keeps its value beside them. A parameter or an order the caller may not use, and an
     * order sent over a stored one they are not given, are refused.
     *
     * @param  SavedViewRecord  $view  The view.
     * @param  ReportDefinition  $definition  Its report.
     * @param  ?array<string, string>  $parameters  The parameters sent, whole; null where none were.
     * @param  bool  $changesSort  Whether an order was sent.
     * @param  ?string  $sort  The order sent.
     * @param  Caller  $caller  Who changes it.
     * @return array<string, string>|Refusal|null The parameters to keep, those sent and those withheld; null where
     *                                            none were sent; a refusal with code `invalidArgument` naming the field.
     */
    public function taken(SavedViewRecord $view, ReportDefinition $definition, ?array $parameters, bool $changesSort, ?string $sort, Caller $caller): array|Refusal|null
    {
        $holds = $this->holds($caller);
        $today = $this->days->today();
        $given = $this->given($view, $holds, $today);
        if ($changesSort && (($view->sort !== null && $given['sort'] === null) || ($sort !== null && ! self::allHeld($this->engine->permissionsAsked($definition, [], $today, $sort), $holds)))) {
            return StandardRefusals::invalidArgument(['sort' => "You can't sort this view by that."], 'The order sent, or the one the view holds, is on a field the caller may not see for everyone.');
        }
        if ($parameters === null) {
            return null;
        }
        $declared = [];
        foreach ($definition->parameters() as $parameter) {
            $declared[$parameter->name] = true;
        }
        $withheld = [];
        foreach ($view->parameters as $name => $value) {
            if (isset($declared[(string) $name]) && ! array_key_exists((string) $name, $given['parameters'])) {
                $withheld[(string) $name] = (string) $value;
            }
        }
        foreach ($parameters as $name => $value) {
            if (array_key_exists($name, $withheld) || ! self::allHeld($this->engine->permissionsAsked($definition, [$name => $value], $today), $holds)) {
                return StandardRefusals::invalidArgument(["parameters.{$name}" => "You can't filter this view on that."], 'The parameter sent is on a field the caller may not see for everyone.');
            }
        }

        return [...$withheld, ...$parameters];
    }

    /**
     * What of a view a caller may be given: the parameters and the order its report declares that they
     * may use, and whether that is all of what it holds that the report declares.
     *
     * @param  SavedViewRecord  $view  The view.
     * @param  \Closure(Permission): bool  $holds  Whether the caller holds a permission for everyone.
     * @param  string  $today  Today, `Y-m-d`.
     * @return array{parameters: array<string, string>, sort: ?string, whole: bool}
     */
    private function given(SavedViewRecord $view, \Closure $holds, string $today): array
    {
        $definition = $this->definitions->find($view->report_key);
        if ($definition === null) {
            return ['parameters' => [], 'sort' => null, 'whole' => false];
        }
        $declared = [];
        foreach ($definition->parameters() as $parameter) {
            $declared[$parameter->name] = true;
        }
        $parameters = [];
        $whole = true;
        foreach ($view->parameters as $name => $value) {
            $one = [(string) $name => (string) $value];
            if (! isset($declared[(string) $name])) {
                continue;
            }
            if (self::allHeld($this->engine->permissionsAsked($definition, $one, $today), $holds)) {
                $parameters = [...$parameters, ...$one];
            } else {
                $whole = false;
            }
        }
        $sort = null;
        if ($view->sort !== null && ReportEngine::sortOf($definition, $view->sort) !== null) {
            if (self::allHeld($this->engine->permissionsAsked($definition, [], $today, $view->sort), $holds)) {
                $sort = $view->sort;
            } else {
                $whole = false;
            }
        }

        return ['parameters' => $parameters, 'sort' => $sort, 'whole' => $whole];
    }

    /**
     * Whether a caller holds a permission for everyone, each asked once.
     *
     * @param  Caller  $caller  The caller.
     * @return \Closure(Permission): bool
     */
    private function holds(Caller $caller): \Closure
    {
        $held = [];

        return function (Permission $permission) use ($caller, &$held): bool {
            return $held[$permission->value] ??= TokenChoice::isGrantedInAreaOf($caller, $permission) && $this->permissions->checkAllRecords($caller, $permission) === true;
        };
    }

    /**
     * Whether each permission is held.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @param  \Closure(Permission): bool  $holds  Whether the caller holds one for everyone.
     */
    private static function allHeld(array $permissions, \Closure $holds): bool
    {
        foreach ($permissions as $permission) {
            if (! $holds($permission)) {
                return false;
            }
        }

        return true;
    }
}
