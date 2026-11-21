<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/reportSchedules/{reportScheduleId}`: deletes a schedule (docs/design.md REP-5), by
 * `removeReportSchedule`, from behind the box that asks first; it sends nothing more. The browser goes
 * back to the list of schedules.
 */
final readonly class RemoveReportSchedule
{
    /** The form's name on the list of schedules. */
    public const string FORM = 'removeSchedule';

    /** The field of a row's Delete that names its schedule, so that after a refusal only that row carries the tag that was sent. */
    public const string SCHEDULE = 'reportScheduleId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list's address.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $reportScheduleId  The schedule's id, from the path.
     */
    public function __invoke(Request $request, string $reportScheduleId): RedirectResponse
    {
        $list = $this->urls->route('admin.reports.schedules.index');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeReportSchedule', self::FORM, $list);
        }
        $removed = $this->api->removeReportSchedule($reportScheduleId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeReportSchedule', self::FORM, $list);
        }

        return $this->outcome->done($request, $list, 'The schedule was deleted.');
    }
}
