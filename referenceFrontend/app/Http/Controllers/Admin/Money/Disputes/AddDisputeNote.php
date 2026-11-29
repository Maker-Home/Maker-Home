<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\AddDisputeNoteRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/disputes/{disputeId}/notes`: add a note to a dispute (docs/design.md PAY-11, W-16 step 2,
 * addDisputeNote): what was sent to the payment company, or what the payer said, from the form Add note opens
 * ({@see ShowAddDisputeNote}). Once added, back on the dispute's page as it was opened, its way back and its
 * stepping kept. A refusal is drawn on the form's own page in the API's words, with what was typed put back;
 * a person known not to be allowed the call is refused there before anything is sent.
 */
final readonly class AddDisputeNote
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The dispute's page.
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
     * @param  Request  $request  The form, with `words` and the idempotency key.
     * @param  string  $disputeId  The dispute's id, from the path.
     */
    public function __invoke(Request $request, string $disputeId): RedirectResponse
    {
        // Back to the page as it was opened, its way back and its stepping kept; a refusal on the form's own page.
        $page = $this->urls->route('admin.disputes.show', ['disputeId' => $disputeId]);
        $backTo = RefererPage::at($request, $page) ?? $page;
        $form = $this->urls->route('admin.disputes.note', ['disputeId' => $disputeId]);
        if ($this->access->knownNotPermitted('addDisputeNote')) {
            return $this->outcome->notPermitted($request, ShowDispute::NOTE_FORM, $form);
        }
        $noted = $this->api->addDisputeNote($disputeId, new AddDisputeNoteRequest(FormInput::text($request, 'words')), MoneyForms::key($request));
        if ($noted instanceof Refusal) {
            return $this->outcome->refused($request, $noted, 'addDisputeNote', ShowDispute::NOTE_FORM, $form);
        }

        return $this->outcome->done($request, $backTo, 'The note is added.');
    }
}
