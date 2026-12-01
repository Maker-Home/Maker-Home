<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\ExtendGraceRequest;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/recoveryCases/{recoveryCaseId}/graceExtension`: extend the grace of the membership a case
 * of a failed payment is for (docs/design.md PAY-26, extendGrace) to a day, with a reason. A day that is
 * not one, or a reason left empty, sends nothing, and the form says so. The case is read for its
 * membership, so the form never names one. On to the case's page as it was opened; a refusal goes back to
 * the form in the API's words, beside the field it names, with what was typed put back, and a person known
 * not to be allowed the call is refused there before anything is sent. The operation is a PUT: sent again
 * it sets the same day and reason, so the form carries no idempotency key.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ExtendGrace
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the case's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  CaseForms  $cases  The case's page as it was opened, where the save goes back to.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
        private CurrentPerson $access,
        private CaseForms $cases,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `until` and `reason`.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.recoveryCases.graceExtension', ['recoveryCaseId' => $recoveryCaseId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('extendGrace')) {
            return $this->outcome->notPermitted($request, ShowExtendGrace::FORM, $backTo);
        }
        $until = MoneyForms::day($request, 'until');
        $reason = trim(FormInput::text($request, 'reason'));
        $faults = [];
        if ($until === null) {
            $faults['until'] = 'Give the last day of grace.';
        }
        if ($reason === '') {
            $faults['reason'] = 'Say why grace is extended.';
        }
        if ($until === null || $faults !== []) {
            return $this->forms->notSent($request, ShowExtendGrace::FORM, $backTo, $faults);
        }
        $case = $this->api->readRecoveryCase($recoveryCaseId);
        if ($case instanceof Refusal) {
            return $this->outcome->refused($request, $case, 'readRecoveryCase', ShowExtendGrace::FORM, $backTo);
        }
        if ($case->type !== InvoiceLineType::MembershipTerm) {
            // The form's page is not drawn for such a case, so the refusal stands on the case's own page.
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::NotFound->value, 'Only a case of a membership has grace to extend.'), null, $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $recoveryCaseId, ...OpenedFrom::keptOrSent($request)]), []);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'extendGrace', ShowExtendGrace::FORM, $backTo);
        }
        $extended = $this->api->extendGrace($case->forId, new ExtendGraceRequest($until, $reason), $etag);
        if ($extended instanceof Refusal) {
            return $this->outcome->refused($request, $extended, 'extendGrace', ShowExtendGrace::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->cases->casePage($request, $recoveryCaseId),
            'Grace is extended to '.MembershipWords::day($until).'.');
    }
}
