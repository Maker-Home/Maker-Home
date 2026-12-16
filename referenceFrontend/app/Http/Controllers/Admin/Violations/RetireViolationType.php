<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/violation-types/{violationTypeId}`: Delete, which retires a violation type (docs/design.md VIO-1,
 * retireViolationType): it is offered on no form from then, and the violations of it keep it. It goes with the
 * version tag of the type as the row drew it ({@see RecordTags}), and redraws the list in place, a refusal
 * drawn at its top. A person who may not delete types is refused before anything is sent.
 */
final readonly class RetireViolationType
{
    /** The name its refusal carries, which the list draws inside itself. */
    public const string FORM = 'retireViolationType';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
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
     * @param  Request  $request  The box's form.
     * @param  string  $violationTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $violationTypeId): RedirectResponse
    {
        $back = $this->urls->route(ViolationTypeList::ROUTE);
        if ($this->access->knownNotPermitted('retireViolationType')) {
            return $this->outcome->notPermitted($request, self::FORM, $back);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireViolationType', self::FORM, $back);
        }
        $retired = $this->api->retireViolationType($violationTypeId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireViolationType', self::FORM, $back);
        }

        return $this->outcome->shown($request, $back, ListViolationTypes::ROWS);
    }
}
