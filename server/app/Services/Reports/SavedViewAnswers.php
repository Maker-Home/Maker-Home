<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Reports\SavedView;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Memberships\MembershipDays;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;

/**
 * Saved views as a caller is given them (docs/design.md REP-3, SEC-10, API-5). A view names its maker
 * whole, or not at all where the caller may not see the maker's name, and says whether the caller may
 * change it, as the permission function answers: only its maker may. A view holds filters and an order
 * on people's fields, so a caller is given each parameter and the order only where they may filter or
 * sort the list so themselves, holding for everyone what the report asks of a run given it
 * ({@see ReportEngine::permissionsAsked()}); any other is left out of what they are given, and running
 * the view with it is refused as the list refuses it. A view of a report no longer offered is given with
 * none of its parameters and no order.
 */
final readonly class SavedViewAnswers
{
    /**
     * @param  PermissionAnswer  $permissions  Who may change a view, and what the caller holds for everyone.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  ReportDefinitions  $definitions  Each view's report.
     * @param  ReportEngine  $engine  What a run with a parameter or an order asks.
     * @param  MembershipDays  $days  Today, so a view is read as a run of today is asked.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private NamesShown $names,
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
        $shown = $this->names->for($caller);
        $held = [];
        $holds = function (Permission $permission) use ($caller, &$held): bool {
            return $held[$permission->value] ??= $this->permissions->holdsForEveryRecord($caller, $permission) === true;
        };
        $today = $this->days->today();
        $answers = [];
        foreach ($views as $view) {
            $definition = $this->definitions->find($view->report_key);
            $parameters = [];
            $sort = null;
            if ($definition !== null) {
                foreach ($view->parameters as $name => $value) {
                    $one = [(string) $name => (string) $value];
                    if (self::allHeld($this->engine->permissionsAsked($definition, $one, $today), $holds)) {
                        $parameters = [...$parameters, ...$one];
                    }
                }
                if ($view->sort !== null && self::allHeld($this->engine->permissionsAsked($definition, [], $today, $view->sort), $holds)) {
                    $sort = $view->sort;
                }
            }
            $maker = $makers[$view->person_id] ?? null;
            $answers[] = SavedView::of(
                $view,
                $parameters,
                $sort,
                $maker !== null && $shown($maker) ? PersonSummary::of($maker) : null,
                $this->permissions->forRecord($caller, Permission::ReportsSavedViewOwn, $view) === true,
            );
        }

        return $answers;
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
