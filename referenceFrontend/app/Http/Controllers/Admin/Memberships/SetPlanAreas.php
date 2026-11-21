<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPlanAreasRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/plans/{planId}/areas`: Save, on the form of a plan's Edit areas (docs/design.md MEM-3,
 * ACC-16, setPlanAreas). Every area ticked is sent, the list whole, and none ticked is every area. The
 * server checks each one. The list goes with the plan's version tag the form was drawn with
 * ({@see RecordTags}), so areas someone else changed meanwhile are refused in the API's words and never
 * undone. Back to the plan's page.
 */
final readonly class SetPlanAreas
{
    /** The form's name on its page. */
    public const string FORM = 'planAreas';

    /** The form's field that carries the ids of the areas ticked. */
    public const string FIELD = 'areaIds';

    /** What the page says once the areas are saved. */
    private const string DONE = 'Areas saved.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page and the form's.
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
     * @param  Request  $request  The form, with `areaIds`, and the tag it was drawn with.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.areas.edit', ['planId' => $planId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPlanAreas', self::FORM, $backTo);
        }
        $ticked = $request->input(self::FIELD);
        $areaIds = array_values(array_filter(is_array($ticked) ? $ticked : [], is_string(...)));
        $set = $this->api->setPlanAreas($planId, new SetPlanAreasRequest($areaIds), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPlanAreas', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plans.show', ['planId' => $planId]), self::DONE);
    }
}
