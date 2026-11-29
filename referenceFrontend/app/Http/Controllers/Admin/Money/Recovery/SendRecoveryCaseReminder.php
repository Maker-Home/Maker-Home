<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/recoveryCases/{recoveryCaseId}/reminders`: send the payer of an open case the payment
 * problem notice again, with a new link to pay what it owes (docs/design.md PAY-26, PAY-35,
 * sendRecoveryCaseReminder), from the case's page or a row of the payments board ({@see CaseForms}). The
 * press carries its idempotency key, so a second press sends nothing more. A refusal, as for a held
 * case, is drawn on the page it came from in the API's words.
 */
final readonly class SendRecoveryCaseReminder
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CaseForms  $cases  Where the press goes back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CaseForms $cases,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with `return` and its idempotency key.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $backTo = $this->cases->doneTo($request, $recoveryCaseId);
        $form = $this->cases->backToBoard($request, $backTo) ? ListRecoveryCases::reminderForm($recoveryCaseId) : ShowRecoveryCase::REMINDER_FORM;
        if ($this->access->knownNotPermitted('sendRecoveryCaseReminder')) {
            return $this->outcome->notPermitted($request, $form, $backTo);
        }
        $sent = $this->api->sendRecoveryCaseReminder($recoveryCaseId, MoneyForms::key($request));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendRecoveryCaseReminder', $form, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'A reminder is on its way to '.$sent->payer->name.', with a new link.');
    }
}
