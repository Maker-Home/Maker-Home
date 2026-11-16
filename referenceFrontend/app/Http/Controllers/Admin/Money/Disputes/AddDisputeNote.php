<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\AddDisputeNoteRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/disputes/{disputeId}/notes`: add a note to a dispute (docs/design.md PAY-11, W-16 step 2,
 * addDisputeNote): what was sent to the payment company, or what the payer said. Back on the dispute's
 * page, where a refusal is drawn beside the form in the API's words, with what was typed put back.
 */
final readonly class AddDisputeNote
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The dispute's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `words` and the idempotency key.
     * @param  string  $disputeId  The dispute's id, from the path.
     */
    public function __invoke(Request $request, string $disputeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.disputes.show', ['disputeId' => $disputeId]);
        $noted = $this->api->addDisputeNote($disputeId, new AddDisputeNoteRequest(FormInput::text($request, 'words')), MoneyForms::key($request));
        if ($noted instanceof Refusal) {
            return $this->outcome->refused($request, $noted, 'addDisputeNote', ShowDispute::NOTE_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The note is added.');
    }
}
