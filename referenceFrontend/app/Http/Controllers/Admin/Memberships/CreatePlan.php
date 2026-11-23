<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\HoursInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans`: make a plan (docs/design.md MEM-3, ACC-16) in one createPlan call, with its price, term,
 * people covered, grace period, and whether it needs approval and can be bought by the public; the areas it
 * grants where any was ticked and the person may see areas, and its hours where any row was filled
 * ({@see PlanLimitsInput}). The form carries the idempotency key its page drew, so a second press, or a press
 * again after an answer whose outcome is not known, makes no second plan and is answered the plan the first
 * made (API-4, R64).
 *
 * A number, a term or a day that cannot be sent is refused before anything is sent. A refusal of any part
 * makes no plan and comes back to this form with what was typed, a refused period beside the row it came
 * from ({@see HoursInput::byRow()}).
 */
final readonly class CreatePlan
{
    /** The form's name on its page, and of the plan's Edit on the plan's page. */
    public const string FORM = 'plan';

    /** What the page says once the plan is made. */
    public const string CREATED = 'The plan was created.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page and the form's.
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
            return $this->outcome->refused($request, $hours, 'createPlan', self::FORM, $backTo);
        }
        $plan = $this->api->createPlan(PlanLimitsInput::createWithLimits($made, $areas, $hours), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($plan instanceof Refusal) {
            return $this->outcome->refused($request, $hours === null ? $plan : HoursInput::byRow($plan, $hours['rows']), 'createPlan', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plans.show', ['planId' => $plan->id]), self::CREATED);
    }
}
