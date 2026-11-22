<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPlanHoursRequest;
use App\ApiClient\SetPlanHoursRequestHours;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\HoursInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/plans/{planId}/hours`: Save, on the form of a plan's Edit hours (docs/design.md MEM-3,
 * ACC-16, setPlanHours). Every row not left blank is sent whole, as typed
 * ({@see HoursInput}), and the server checks each time: none sent is every hour. The rows go with the
 * plan's version tag the form was drawn with ({@see RecordTags}), so hours someone else changed meanwhile
 * are refused in the API's words and never undone. A refusal of one period, which the API names by its
 * place in what was sent, is drawn beside the row it came from. Back to the plan's page. A press of
 * "+ Add hours" or a row's Remove sent with script off saves nothing and draws the form again with one
 * row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class SetPlanHours
{
    /** The form's name on its page. */
    public const string FORM = 'planHours';

    /** What the page says once the hours are saved. */
    private const string DONE = 'Hours saved.';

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
     * @param  Request  $request  The form, with `hours`, each row by its place on the form, and the tag it was drawn with.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.hours.edit', ['planId' => $planId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPlanHours', self::FORM, $backTo);
        }
        $sent = HoursInput::read($request);
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'setPlanHours', self::FORM, $backTo);
        }
        $set = $this->api->setPlanHours($planId, new SetPlanHoursRequest(array_map(
            static fn (array $period): SetPlanHoursRequestHours => new SetPlanHoursRequestHours($period['dayOfWeek'], $period['opens'], $period['closes']), $sent['periods'])), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, HoursInput::byRow($set, $sent['rows']), 'setPlanHours', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plans.show', ['planId' => $planId]), self::DONE);
    }
}
