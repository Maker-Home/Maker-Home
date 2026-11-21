<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans/{planId}`: change a plan, its price included (docs/design.md MEM-3, changePlan).
 * Only the fields typed otherwise than the page was drawn with are sent ({@see PlanInput::toChange()}),
 * and a form with nothing changed calls nothing. A change the plan's memberships still depend on is
 * refused, in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ChangePlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page.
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
     * @param  Request  $request  The form's request.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.show', ['planId' => $planId]);
        $change = (new PlanInput($request))->toChange();
        if ($change === null) {
            return $this->outcome->done($request, $backTo, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePlan', 'plan', $backTo);
        }
        $changed = $change instanceof Refusal ? $change : $this->api->changePlan($planId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePlan', 'plan', $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The plan was changed.');
    }
}
