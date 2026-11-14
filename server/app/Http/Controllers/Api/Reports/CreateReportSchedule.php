<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Reports\CreateReportScheduleRequest;
use App\Http\Resources\Reports\ReportSchedule;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportSchedules;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Schedule a report, or a saved view of it, to be sent daily, weekly or monthly (docs/design.md REP-5,
 * REP-7, SLK-10), to the holders of a role, worked out each time it is sent, or to a shared place, with
 * a proof each time. A report that holds personal data sent to a role is an export path, so its maker
 * needs the permission to export personal data; a place is posted only the report's name, its day and
 * how many rows it found.
 */
final readonly class CreateReportSchedule
{
    /**
     * @param  ReportSchedules  $schedules  The schedules.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  SavedViews  $views  The view it names, and the caller's person.
     * @param  RoleService  $roles  The role it names.
     */
    public function __construct(
        private ReportSchedules $schedules,
        private ReportDefinitions $definitions,
        private SavedViews $views,
        private RoleService $roles,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateReportScheduleRequest  $request  What, how often and where.
     * @return ReportSchedule|Refusal `unknownReference` for a report, a view or a role that is not there;
     *                                as running the report; or `exportPermissionNeeded`.
     */
    public function __invoke(CreateReportScheduleRequest $request): ReportSchedule|Refusal
    {
        $caller = Caller::of($request);
        $definition = $this->definitions->find($request->reportKey());
        $maker = $this->views->personOf($caller);
        $viewId = $request->savedViewId();
        $view = $viewId === null ? null : $this->views->find($viewId);
        $roleId = $request->roleId();
        $role = $roleId === null ? null : $this->roles->find($roleId);
        if ($definition === null || $maker === null) {
            return self::unknown('reportKey');
        }
        if ($viewId !== null && $view === null) {
            return self::unknown('savedViewId');
        }
        if ($roleId !== null && $role === null) {
            return self::unknown('roleId');
        }
        $schedule = $this->schedules->create($caller, $maker, $definition, $view, $request->frequency(), $role, $request->place());

        return $schedule instanceof Refusal ? $schedule : ReportSchedule::of($schedule, $this->schedules->namesOf($schedule));
    }

    /**
     * The refusal of a reference to something that is not there.
     *
     * @param  string  $field  The field that names it.
     */
    private static function unknown(string $field): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'Something this names is not there.', 'The report, the saved view or the role named was not found.', [$field => 'Not found.']);
    }
}
