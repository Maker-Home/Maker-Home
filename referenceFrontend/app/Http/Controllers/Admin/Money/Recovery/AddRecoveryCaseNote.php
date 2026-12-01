<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\AddRecoveryCaseNoteRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/recoveryCases/{recoveryCaseId}/notes`: write a note on a case of a failed payment
 * (docs/design.md PAY-26, PAY-35, addRecoveryCaseNote), from one of two forms, named in the field `form`.
 * The form Add note opens on the case's Notes card ({@see ShowAddRecoveryCaseNote}) records a contact where
 * "I contacted the payer" is ticked, and goes back to the case's page as it was opened; Log a contact ({@see ShowLogContact}) always records one, and goes back
 * to the payments board where it was opened from there ({@see CaseForms}). A contact is the case's last
 * contact, so the case leaves the queue of payments to recover. A note left empty sends nothing, and the
 * form says so. The form carries its idempotency key, so a second press writes nothing more. A refusal
 * goes back to the form in the API's words, with what was typed put back; a person known not to be allowed
 * the call is refused there before anything is sent.
 */
final readonly class AddRecoveryCaseNote
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The forms' pages.
     * @param  CaseForms  $cases  Where the form goes back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private CaseForms $cases,
        private FormOutcome $outcome,
        private MoneyForms $forms,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `form`, `words`, `contact`, `return` and its idempotency key.
     * @param  string  $recoveryCaseId  The case's id, from the path.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $logsContact = FormInput::text($request, 'form') === ShowLogContact::FORM;
        $form = $logsContact ? ShowLogContact::FORM : ShowRecoveryCase::NOTE_FORM;
        $backTo = $logsContact
            ? $this->urls->route('admin.recoveryCases.contact', array_filter(['recoveryCaseId' => $recoveryCaseId, CaseForms::RETURN => CaseForms::fromBoard($request) ? CaseForms::BOARD : null, ...OpenedFrom::keptOrSent($request)]))
            : $this->urls->route('admin.recoveryCases.note', ['recoveryCaseId' => $recoveryCaseId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('addRecoveryCaseNote')) {
            return $this->outcome->notPermitted($request, $form, $backTo);
        }
        $words = trim(FormInput::text($request, 'words'));
        if ($words === '') {
            return $this->forms->notSent($request, $form, $backTo, ['words' => $logsContact ? 'Say what was said, or how the payer was reached.' : 'Write the note.']);
        }
        $contact = $logsContact || FormInput::ticked($request, 'contact');
        $note = $this->api->addRecoveryCaseNote($recoveryCaseId, new AddRecoveryCaseNoteRequest($words, $contact), MoneyForms::key($request));
        if ($note instanceof Refusal) {
            return $this->outcome->refused($request, $note, 'addRecoveryCaseNote', $form, $backTo);
        }

        return $this->outcome->done($request, $logsContact ? $this->cases->doneTo($request, $recoveryCaseId) : $this->cases->casePage($request, $recoveryCaseId),
            $contact ? 'The contact is logged.' : 'The note is added.');
    }
}
