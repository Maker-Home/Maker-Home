<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/recoveryCases/{recoveryCaseId}/hold`: release the hold on a case of a failed payment
 * (docs/design.md PAY-26, releaseRecoveryCase): its messages start again from the first and the payment
 * may be retried again. Back on the case's page as it was opened, where a refusal is drawn in the API's
 * words inside the press's box, or as a notice where its box is not drawn; a person known not to be allowed
 * the call is refused so before anything is sent.
 */
final readonly class ReleaseRecoveryCase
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
        if ($this->access->knownNotPermitted('releaseRecoveryCase')) {
            return $this->outcome->notPermitted($request, ShowRecoveryCase::RELEASE_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'releaseRecoveryCase', ShowRecoveryCase::RELEASE_FORM, $backTo);
        }
        $released = $this->api->releaseRecoveryCase($recoveryCaseId, $etag);
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'releaseRecoveryCase', ShowRecoveryCase::RELEASE_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The hold is released. The messages start again from the first.');
    }
}
