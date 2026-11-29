<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/recoveryCases/{recoveryCaseId}/graceExtension`: remove the extension of the grace of the
 * membership a case of a failed payment is for (docs/design.md PAY-26, clearGraceExtension), so its grace
 * ends when its plan says again. The case is read for its membership. Back on the case's page as it was
 * opened, where a refusal is drawn in the API's words beside the extension; a person known not to be
 * allowed the call is refused so before anything is sent.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ClearGraceExtension
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The case's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  What the person may do.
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
     * @param  Request  $request  The press.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        // Back to the page as it was opened, its way back and its stepping kept.
        $page = $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $recoveryCaseId]);
        $backTo = RefererPage::at($request, $page) ?? $page;
        if ($this->access->knownNotPermitted('clearGraceExtension')) {
            return $this->outcome->notPermitted($request, ShowRecoveryCase::CLEAR_EXTENSION_FORM, $backTo);
        }
        $case = $this->api->readRecoveryCase($recoveryCaseId);
        if ($case instanceof Refusal) {
            return $this->outcome->refused($request, $case, 'readRecoveryCase', ShowRecoveryCase::CLEAR_EXTENSION_FORM, $backTo);
        }
        if ($case->type !== InvoiceLineType::MembershipTerm) {
            // The case's page draws no form to remove an extension for such a case, so the refusal is its notice.
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::NotFound->value, 'Only a case of a membership has grace to extend.'), null, $backTo, []);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearGraceExtension', ShowRecoveryCase::CLEAR_EXTENSION_FORM, $backTo);
        }
        $cleared = $this->api->clearGraceExtension($case->forId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearGraceExtension', ShowRecoveryCase::CLEAR_EXTENSION_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The extension is removed. Grace ends when the plan says.');
    }
}
