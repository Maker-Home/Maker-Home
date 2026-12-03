<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Proofs;

use App\ApiClient\ApiClient;
use App\ApiClient\RecordProofRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/proofs`: record a proof for a lower price on a person (docs/design.md
 * MEM-23, recordProof): its type and the day it runs out. Nothing of the document is sent. The proof is
 * sent with the idempotency key the form's page drew, so a second press records no second proof (API-4). A
 * refusal goes back to the form, in the server's words at the field it names; a save redraws the Proofs
 * card of the person's page.
 */
final readonly class RecordProof
{
    /** The form's name on its page. */
    public const string FORM = 'recordProof';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.proofs.create', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $made = $this->api->recordProof($personId, new RecordProofRequest(FormInput::text($request, 'proofTypeId'), FormInput::text($request, 'runsOutOn')), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'recordProof', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]), 'Proof recorded.');
    }
}
