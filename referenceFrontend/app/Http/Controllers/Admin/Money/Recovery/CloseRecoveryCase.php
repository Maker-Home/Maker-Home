<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\CloseRecoveryCaseRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/recoveryCases/{recoveryCaseId}/closure`: close a case of a failed payment with a reason
 * (docs/design.md PAY-22, R647, closeRecoveryCase): its messages stop and it is retried no more, and what
 * it still owes stays owed. A reason left empty sends nothing, and the form says so. On to the case's
 * page as it was opened; a refusal goes back to the form in the API's words, with what was typed put
 * back, and a person known not to be allowed the call is refused there before anything is sent.
 */
final readonly class CloseRecoveryCase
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
     * @param  Request  $request  The form, with `reason`.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.recoveryCases.close', ['recoveryCaseId' => $recoveryCaseId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('closeRecoveryCase')) {
            return $this->outcome->notPermitted($request, ShowCloseRecoveryCase::FORM, $backTo);
        }
        $reason = trim(FormInput::text($request, 'reason'));
        if ($reason === '') {
            return $this->forms->notSent($request, ShowCloseRecoveryCase::FORM, $backTo, ['reason' => 'Say why the case is closed.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'closeRecoveryCase', ShowCloseRecoveryCase::FORM, $backTo);
        }
        $closed = $this->api->closeRecoveryCase($recoveryCaseId, new CloseRecoveryCaseRequest($reason), $etag);
        if ($closed instanceof Refusal) {
            return $this->outcome->refused($request, $closed, 'closeRecoveryCase', ShowCloseRecoveryCase::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->cases->casePage($request, $recoveryCaseId),
            'The case is closed. No more messages or retries follow, and what it owes stays owed.');
    }
}
