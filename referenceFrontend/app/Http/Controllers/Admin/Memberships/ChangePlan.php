<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\HoursInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans/{planId}`: save a plan's one Edit (docs/design.md MEM-3, ACC-16), sending only what was
 * typed otherwise than the form was drawn with; a form sent with nothing changed calls nothing. None of its
 * operations asks a reauthentication. Its calls go in one order, each with the version tag the call before it
 * answered ({@see SeveralCallSave}):
 *
 * 1. Its own fields, its price included (changePlan, {@see PlanInput::toChange()}). A change the plan's
 *    memberships still depend on is refused, in the API's words.
 * 2. The areas it grants (setPlanAreas), the ticks whole, where the group Areas was drawn, the person may
 *    see areas, and what was ticked changed ({@see PlanLimitsInput::areasToSet()}).
 * 3. Its hours (setPlanHours), every row not left blank, whole, where the group Hours changed
 *    ({@see PlanLimitsInput::hoursToSet()}); a refusal of one period, which the API names by its place in
 *    what was sent, is drawn beside the row it came from ({@see HoursInput::byRow()}).
 *
 * A number, a term or a day that cannot be sent is refused before anything is sent. A refusal with nothing
 * saved yet comes back to the form in the server's words, with what was typed; one after an earlier call
 * saved comes back with the refusal at its field and the line that the other changes were saved, with
 * everything typed put back but the tag, which, with the values the form was drawn with, is the plan's as it
 * now stands ({@see SeveralCallSave::refusedAfterSaving()}). A refusal with nothing saved, the frontend's own
 * included, puts back the tag that was sent and the values as drawn with what was typed
 * ({@see RecordTags::keptFromSending()}), so a press again over a change made meanwhile is refused. A press of "+ Add hours" or a row's Remove sent with script
 * off saves nothing and draws the form again with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangePlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of a later call, for the form's page.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  CurrentPerson  $access  Whether the person may see areas, and so set them.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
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
        $backTo = $this->urls->route('admin.plans.show', ['planId' => $planId]);
        $rows = $this->outcome->rowsChanged($request, CreatePlan::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $change = (new PlanInput($request))->toChange();
        if ($change instanceof Refusal) {
            return $this->outcome->refused($request, $change, 'changePlan', CreatePlan::FORM, $backTo);
        }
        $areas = $this->access->holds(PermissionKey::AccessAreaView) ? PlanLimitsInput::areasToSet($request) : null;
        $hours = PlanLimitsInput::hoursToSet($request);
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'setPlanHours', CreatePlan::FORM, $backTo);
        }
        if ($change === null && $areas === null && $hours === null) {
            return $this->outcome->done($request, $backTo, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePlan', CreatePlan::FORM, $backTo);
        }
        $save = new SeveralCallSave($etag, ($change === null ? 0 : 1) + ($areas === null ? 0 : 1) + ($hours === null ? 0 : 1));
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changePlan($planId, $change, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changePlan', $backTo);
            }
        }
        if ($areas !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setPlanAreas($planId, $areas, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setPlanAreas', $backTo);
            }
        }
        if ($hours !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setPlanHours($planId, $hours['body'], $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, HoursInput::byRow($refused, $hours['rows']), 'setPlanHours', $backTo);
            }
        }

        return $this->outcome->done($request, $backTo, 'The plan was changed.');
    }

    /**
     * Where a call is refused: back to the form, with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise with what was typed.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $backTo  The form's page.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $backTo): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->feedback, $this->refusals->forPerson($refused, $operation), CreatePlan::FORM, $backTo)
            ?? $this->outcome->refused($request, $refused, $operation, CreatePlan::FORM, $backTo);
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Plan|Refusal  $answer  The API's answer.
     */
    private static function tagOf(Plan|Refusal $answer): Refusal|string
    {
        return $answer instanceof Refusal ? $answer : $answer->etag;
    }
}
