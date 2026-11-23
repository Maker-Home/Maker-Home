<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\HoursInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans`: make a plan (docs/design.md MEM-3, ACC-16), with its price, term, people covered,
 * grace period, and whether it needs approval and can be bought by the public (createPlan); then, in the
 * same save, the areas it grants (setPlanAreas) where any was ticked and the person may see areas, and its
 * hours (setPlanHours) where any row was filled ({@see PlanLimitsInput}), each with the version tag the call
 * before it answered. The form carries the idempotency key its page drew, so a second press, or a press again
 * after an answer whose outcome is not known, makes no second plan (API-4, R64); where the first press set
 * the areas and the hours, the second is answered that the plan was created ({@see madeBefore()}).
 *
 * A number, a term or a day that cannot be sent is refused before anything is sent, and a refusal of the
 * plan comes back to this form with what was typed. Where the areas or the hours are refused once the plan
 * was made, the browser goes to the new plan's page, which says that the plan was created, then the refusal
 * at its field and the line that the other changes were saved, or, where the hours were still to come after
 * refused areas, that some were and the rest is to be sent again, its Edit drawn with what was typed and the
 * plan's tag as it stands ({@see SeveralCallSave::refusedAfterSaving()}).
 */
final readonly class CreatePlan
{
    /** The form's name on its page, and of the plan's Edit on the plan's page. */
    public const string FORM = 'plan';

    /** What the page says once the plan is made, its areas and hours refused or not. */
    public const string CREATED = 'The plan was created.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  The refusal of a later call, for the plan's page.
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
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.create');
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $made = (new PlanInput($request))->toCreate();
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createPlan', self::FORM, $backTo);
        }
        $areas = $this->access->holds(PermissionKey::AccessAreaView) ? PlanLimitsInput::areasToSet($request) : null;
        $hours = PlanLimitsInput::hoursToSet($request);
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'setPlanHours', self::FORM, $backTo);
        }
        $plan = $this->api->createPlan($made, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($plan instanceof Refusal) {
            return $this->outcome->refused($request, $plan, 'createPlan', self::FORM, $backTo);
        }
        $page = $this->urls->route('admin.plans.show', ['planId' => $plan->id]);
        $save = new SeveralCallSave($plan->etag, ($areas === null ? 0 : 1) + ($hours === null ? 0 : 1));
        $save->savedOutside($plan->etag);
        $planId = $plan->id;
        if ($areas !== null) {
            $plan = $this->api->setPlanAreas($plan->id, $areas, $plan->etag);
            $save->madeOutside(self::tagOf($plan));
            if ($plan instanceof Refusal) {
                return $this->refusedAfterMaking($request, $save, $plan, 'setPlanAreas', $planId, $page);
            }
        }
        if ($hours !== null) {
            $plan = $this->api->setPlanHours($plan->id, $hours['body'], $plan->etag);
            $save->madeOutside(self::tagOf($plan));
            if ($plan instanceof Refusal) {
                return $this->refusedAfterMaking($request, $save, HoursInput::byRow($plan, $hours['rows']), 'setPlanHours', $planId, $page);
            }
        }

        return $this->outcome->done($request, $page, self::CREATED);
    }

    /**
     * Where the areas or the hours are refused once the plan was made: to the new plan's page, which says
     * first that the plan was created, then the refusal at its field and the line of what was saved
     * ({@see SeveralCallSave::refusedAfterSaving()}), its Edit holding what was typed.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The save, the plan made counted in it.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $planId  The new plan.
     * @param  string  $page  The new plan's page.
     */
    private function refusedAfterMaking(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $planId, string $page): RedirectResponse
    {
        if (RecordTags::isStale(RefusalCode::tryFrom($refused->error->code)) && $this->madeBefore($request, $planId)) {
            return $this->outcome->done($request, $page, self::CREATED);
        }
        $this->feedback->done(self::CREATED);

        return $save->refusedAfterSaving($request, $this->feedback, $this->refusals->forPerson($refused, $operation), self::FORM, $page)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $page);
    }

    /**
     * Whether the plan already grants the areas and holds the hours typed: the same press sent again with
     * the same key, after the first made the plan and set them. createPlan then answers the plan as it first
     * made it, with the tag of before its areas and hours were set, so the setter is refused as stale; the
     * plan read now shows whether what was typed is in place, and the save says it was created rather than
     * that someone changed it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $planId  The plan.
     */
    private function madeBefore(Request $request, string $planId): bool
    {
        $plan = $this->api->readPlan($planId);
        if (! $plan instanceof Plan) {
            return false;
        }
        // The form as if drawn from the plan as it now stands: a group the form did not draw stays undrawn.
        $fields = $request->request->all();
        foreach ([PlanLimitsInput::DRAWN_AREAS => PlanLimitsInput::drawnAreas($plan), PlanLimitsInput::DRAWN_HOURS => PlanLimitsInput::drawnHours($plan)] as $field => $drawn) {
            if (is_string($fields[$field] ?? null)) {
                $fields[$field] = $drawn;
            }
        }
        $now = $request->duplicate(null, $fields);

        return PlanLimitsInput::areasToSet($now) === null && PlanLimitsInput::hoursToSet($now) === null;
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
