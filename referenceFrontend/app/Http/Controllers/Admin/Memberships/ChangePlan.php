<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\HoursInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/plans/{planId}`: the Save of a plan's page, which is its form (docs/design.md MEM-3, ACC-16,
 * D317), in one changePlan call, sending only what was typed otherwise than the form was drawn with; a form
 * sent with nothing changed calls nothing. A plan's Save sets what its people are charged and where and when
 * they may go in. A person known not to be allowed to change a plan is refused before anything is read or sent
 * ({@see FormOutcome::notPermitted()}), and the group Areas is left out only where the token was read and
 * says the person may not list the areas; a group drawn closed sends nothing to read. The operation asks no reauthentication. The call carries:
 *
 * - its own fields, its price included ({@see PlanInput::toChange()}). A change the plan's memberships still
 *   depend on is refused, in the API's words;
 * - the areas it grants, the ticks whole, where the group Areas is open and what was ticked changed
 *   ({@see PlanLimitsInput::areasToSet()});
 * - its hours, every row not left blank, whole, where the group Hours changed
 *   ({@see PlanLimitsInput::hoursToSet()}); a refusal of one period, which the API names by its place in what
 *   was sent, is drawn beside the row it came from ({@see HoursInput::byRow()}).
 *
 * The call carries the version tag the form was drawn with, so a save over a plan changed since is refused in
 * the server's words. A number, a term or a day that cannot be sent is refused before anything is sent. A
 * refusal of any part changes nothing, and comes back to the plan's page, the list it was opened from kept,
 * with the refusal at its field, what was typed, the tag that was sent and the values as drawn
 * ({@see RecordTags::keptFromSending()}), so a press again over a change made meanwhile is refused. A press of
 * "+ Add hours" or a row's Remove sent with script off saves nothing and draws the page again with one row
 * more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangePlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed to change a plan.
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
        $page = $this->urls->route('admin.plans.show', ['planId' => $planId, ...OpenedFrom::kept($request)]);
        if ($this->access->knownNotPermitted('changePlan')) {
            return $this->outcome->notPermitted($request, CreatePlan::FORM, $page);
        }
        $rows = $this->outcome->rowsChanged($request, CreatePlan::FORM, $page);
        if ($rows !== null) {
            return $rows;
        }
        $change = (new PlanInput($request))->toChange();
        if ($change instanceof Refusal) {
            return $this->outcome->refused($request, $change, 'changePlan', CreatePlan::FORM, $page);
        }
        // A group drawn closed sends nothing to read; where the token cannot be read now, the ticks typed are sent and the server decides.
        $areas = $this->access->knownNotPermitted('listAreas') ? null : PlanLimitsInput::areasToSet($request);
        $hours = PlanLimitsInput::hoursToSet($request);
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'changePlan', CreatePlan::FORM, $page);
        }
        $body = PlanLimitsInput::changeWithLimits($change, $areas, $hours);
        if ($body === null) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePlan', CreatePlan::FORM, $page);
        }
        $plan = $this->api->changePlan($planId, $body, $etag);
        if ($plan instanceof Refusal) {
            return $this->outcome->refused($request, $hours === null ? $plan : HoursInput::byRow($plan, $hours['rows']), 'changePlan', CreatePlan::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The plan was changed.');
    }
}
