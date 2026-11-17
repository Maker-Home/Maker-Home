<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateReportScheduleRequest;
use App\ApiClient\CreateReportScheduleRequestPlace;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\ReportScheduleFrequency;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reportSchedules`: makes a schedule (docs/design.md REP-5, REP-7), by `createReportSchedule`,
 * which asks the person to confirm it is them where no recent confirmation stands: the browser goes back to
 * the form's page with that dialog, whose one answer sends the form again. It sends the report, the saved
 * view chosen or none, how often, and the role or the chat channel the form's choice names, never both, with
 * the form's idempotency key, so a second press makes no second schedule. The browser goes to the list of
 * schedules.
 */
final readonly class CreateReportSchedule
{
    /** The form's name on its page. */
    public const string FORM = 'schedule';

    /** The choice of sending to a role. */
    public const string TO_ROLE = 'role';

    /** The choice of posting to a chat channel. */
    public const string TO_PLACE = 'place';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  What the form's page says when the form is sent without a frequency.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.reports.schedules.create');
        $frequency = ReportScheduleFrequency::tryFrom(FormInput::text($request, 'frequency'));
        if ($frequency === null) {
            $this->feedback->refused(new ShownRefusal('malformed', 'Choose how often it is sent.', ['frequency' => 'Choose Daily, Weekly or Monthly.']), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($form, 303);
        }
        $made = $this->api->createReportSchedule(self::body($request, $frequency), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createReportSchedule', self::FORM, $form, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.reports.schedules.index'), 'The schedule was created.');
    }

    /**
     * The operation's body, as the form gives it: a role or a place by the choice, and a view only where
     * one was chosen.
     *
     * @param  Request  $request  The form.
     * @param  ReportScheduleFrequency  $frequency  How often.
     */
    public static function body(Request $request, ReportScheduleFrequency $frequency): CreateReportScheduleRequest
    {
        $toPlace = FormInput::text($request, 'sendTo') === self::TO_PLACE;

        return new CreateReportScheduleRequest(
            FormInput::text($request, 'reportKey'),
            $frequency,
            FormInput::filled($request, 'savedViewId') ?? Omitted::Field,
            $toPlace ? Omitted::Field : FormInput::text($request, 'roleId'),
            $toPlace ? new CreateReportScheduleRequestPlace(FormInput::text($request, 'pluginId'), FormInput::text($request, 'place')) : Omitted::Field,
        );
    }
}
