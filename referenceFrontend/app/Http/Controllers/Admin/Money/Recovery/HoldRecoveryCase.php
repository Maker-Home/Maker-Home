<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\HoldRecoveryCaseRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/recoveryCases/{recoveryCaseId}/hold`: hold a case of a failed payment (docs/design.md
 * PAY-26, holdRecoveryCase) with a reason and, for a promise to pay, the day the payment is expected. A
 * reason left empty, or a day that is not one, sends nothing, and the form says so. On to the case's
 * page as it was opened; a refusal goes back to the form in the API's words, with what was typed put
 * back, and a person known not to be allowed the call is refused there before anything is sent.
 */
final readonly class HoldRecoveryCase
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
     * @param  Request  $request  The form, with `reason` and `expectedPaymentOn`.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.recoveryCases.hold', ['recoveryCaseId' => $recoveryCaseId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('holdRecoveryCase')) {
            return $this->outcome->notPermitted($request, ShowHoldRecoveryCase::FORM, $backTo);
        }
        $reason = trim(FormInput::text($request, 'reason'));
        $typedDay = FormInput::filled($request, 'expectedPaymentOn');
        $day = MoneyForms::day($request, 'expectedPaymentOn');
        $faults = [];
        if ($reason === '') {
            $faults['reason'] = 'Say why the case is held.';
        }
        if ($typedDay !== null && $day === null) {
            $faults['expectedPaymentOn'] = 'Give a day, or leave it empty.';
        }
        if ($faults !== []) {
            return $this->forms->notSent($request, ShowHoldRecoveryCase::FORM, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'holdRecoveryCase', ShowHoldRecoveryCase::FORM, $backTo);
        }
        $held = $this->api->holdRecoveryCase($recoveryCaseId, new HoldRecoveryCaseRequest($reason, $day ?? Omitted::Field), $etag);
        if ($held instanceof Refusal) {
            return $this->outcome->refused($request, $held, 'holdRecoveryCase', ShowHoldRecoveryCase::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->cases->casePage($request, $recoveryCaseId),
            $day !== null
                ? 'The case is on hold until '.MembershipWords::day($day).'. No message or retry follows until then.'
                : 'The case is on hold. No message or retry follows until it is released.');
    }
}
