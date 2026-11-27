<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\HoursInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans/{planId}`: save a plan's one Edit (docs/design.md MEM-3, ACC-16) in one changePlan call, and
 * back to the plan's page, which says so,
 * sending only what was typed otherwise than the form was drawn with; a form sent with nothing changed calls
 * nothing. The operation asks no reauthentication. The call carries:
 *
 * - its own fields, its price included ({@see PlanInput::toChange()}). A change the plan's memberships still
 *   depend on is refused, in the API's words;
 * - the areas it grants, the ticks whole, where the group Areas was drawn, the person may see areas, and what
 *   was ticked changed ({@see PlanLimitsInput::areasToSet()});
 * - its hours, every row not left blank, whole, where the group Hours changed
 *   ({@see PlanLimitsInput::hoursToSet()}); a refusal of one period, which the API names by its place in what
 *   was sent, is drawn beside the row it came from ({@see HoursInput::byRow()}).
 *
 * A number, a term or a day that cannot be sent is refused before anything is sent. A refusal of any part
 * changes nothing, and comes back to the form's own page ({@see ShowPlan::edit()}) in the server's words, with what was typed, the tag that was
 * sent and the values as drawn ({@see RecordTags::keptFromSending()}), so a press again over a change made
 * meanwhile is refused. A press of "+ Add hours" or a row's Remove sent with script off saves nothing and draws
 * the form again with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangePlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person may see areas, and so set them.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): RedirectResponse
    {
        $page = $this->urls->route('admin.plans.show', ['planId' => $planId]);
        $backTo = $this->urls->route('admin.plans.edit', ['planId' => $planId]);
        $rows = $this->outcome->rowsChanged($request, CreatePlan::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $change = (new PlanInput($request))->toChange();
        if ($change instanceof Refusal) {
            return $this->outcome->refused($request, $change, 'changePlan', CreatePlan::FORM, $backTo);
        }
        $areas = $this->access->mayCall('listAreas') ? PlanLimitsInput::areasToSet($request) : null;
        $hours = PlanLimitsInput::hoursToSet($request);
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'changePlan', CreatePlan::FORM, $backTo);
        }
        $body = PlanLimitsInput::changeWithLimits($change, $areas, $hours);
        if ($body === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePlan', CreatePlan::FORM, $backTo);
        }
        $plan = $this->api->changePlan($planId, $body, $etag);
        if ($plan instanceof Refusal) {
            return $this->outcome->refused($request, $hours === null ? $plan : HoursInput::byRow($plan, $hours['rows']), 'changePlan', CreatePlan::FORM, $backTo);
        }

        return $this->outcome->done($request, $page, 'The plan was changed.');
    }
}
