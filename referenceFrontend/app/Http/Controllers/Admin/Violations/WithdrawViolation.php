<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\WithdrawViolationRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/violations/{violationId}/withdraw`: withdraw a violation with a reason (docs/design.md VIO-8,
 * withdrawViolation): it counts for nothing from now, stays on the record as withdrawn with who, when and why,
 * and is never undone; where its type told the person, they are told it is withdrawn. It goes with the version
 * tag of the violation as its form drew it ({@see RecordTags}) and the form's idempotency key. A refusal goes
 * back to the form in the server's words; a save redraws the page it was opened from ({@see ViolationModals}).
 * A person who may not withdraw violations is refused before anything is sent.
 */
final readonly class WithdrawViolation
{
    /** The form's name on its page. */
    public const string FORM = 'withdrawViolation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  ViolationModals  $modals  Where the form leads back to.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private ViolationModals $modals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `reason`, the person it is for (`personId`), where it was opened from, its key and its tag.
     * @param  string  $violationId  The violation's id, from the path.
     */
    public function __invoke(Request $request, string $violationId): RedirectResponse
    {
        $form = $this->urls->route('admin.violations.withdraw', ['violationId' => $violationId, ...ViolationModals::carried($request)]);
        if ($this->access->knownNotPermitted('withdrawViolation')) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawViolation', self::FORM, $form);
        }
        $withdrawn = $this->api->withdrawViolation($violationId, new WithdrawViolationRequest(trim(FormInput::text($request, 'reason'))), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawViolation', self::FORM, $form);
        }

        return $this->outcome->shown($request, $this->modals->back($request, $violationId, $withdrawn->personId), ViolationModals::parts($request));
    }
}
