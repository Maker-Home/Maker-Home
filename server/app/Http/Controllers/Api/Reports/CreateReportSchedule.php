<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Http\Requests\Reports\CreateReportScheduleRequest;
use App\Http\Resources\Reports\ReportSchedule;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportSchedules;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Schedule a report, or a saved view of it, to be sent daily, weekly or monthly (docs/design.md REP-5,
 * REP-7, SLK-10), to the holders of a role, worked out each time it is sent, or to a destination, with
 * a recent reauthentication. A report that holds personal data sent to a role is an export path, so its maker
 * needs the permission to export personal data. It is made with the parameters and the group of the
 * saved view it names, copied then; a destination is posted only the report's name and its day, with how many
 * rows it found only for a report that holds no personal data. An integration key given the permission
 * makes a schedule too, which records the key as its maker and sends while the key stands and holds what
 * the report asks (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class CreateReportSchedule
{
    /**
     * @param  ReportSchedules  $schedules  The schedules.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  SavedViews  $views  The view it names.
     * @param  RoleService  $roles  The role it names.
     * @param  ActedByCaller  $actors  Who makes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a schedule keeps the key yet.
     */
    public function __construct(
        private ReportSchedules $schedules,
        private ReportDefinitions $definitions,
        private SavedViews $views,
        private RoleService $roles,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateReportScheduleRequest  $request  What, how often and where.
     * @return ReportSchedule|Refusal `unknownReference` for a report, a view or a role that is not there;
     *                                as running the report; `exportPermissionNeeded`; or `unavailable`
     *                                for a key while the update that keeps it has not run.
     */
    public function __invoke(CreateReportScheduleRequest $request): ReportSchedule|Refusal
    {
        $caller = Caller::of($request);
        $definition = $this->definitions->find($request->reportKey());
        $maker = $this->actors->of($caller);
        $viewId = $request->savedViewId();
        $view = $viewId === null ? null : $this->views->find($viewId);
        $roleId = $request->roleId();
        $role = $roleId === null ? null : $this->roles->find($roleId);
        if ($definition === null || $maker === null) {
            return ReportSchedules::unknownReference('reportKey');
        }
        $pending = $this->keyColumns->refusal($maker, 'schedule reports', ['report_schedules.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        if ($viewId !== null && $view === null) {
            return ReportSchedules::unknownReference('savedViewId');
        }
        if ($roleId !== null && $role === null) {
            return ReportSchedules::unknownReference('roleId');
        }
        $schedule = $this->schedules->create($caller, $maker, $definition, $view, $request->frequency(), $role, $request->destination());

        return $schedule instanceof Refusal ? $schedule : ReportSchedule::of($schedule, $this->schedules->namesOf($schedule));
    }
}
