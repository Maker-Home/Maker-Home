<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Proofs;

use App\ApiClient\ApiClient;
use App\ApiClient\EndProofRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/proofs/{proofId}/end`: end a proof for a lower price early, with a reason
 * (docs/design.md MEM-23, endProof). From today its holder's lower price no longer applies. It goes with
 * the version tag of the proof as its form drew it ({@see RecordTags}). A refusal goes back to the form in
 * the server's words; a save redraws the Proofs card of the person's page.
 */
final readonly class EndProof
{
    /** The form's name on its page. */
    public const string FORM = 'endProof';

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
     * @param  Request  $request  The form's request, with `reason`.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $proofId  The proof's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $proofId): RedirectResponse
    {
        $form = $this->urls->route('admin.people.proofs.end', ['personId' => $personId, 'proofId' => $proofId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endProof', self::FORM, $form);
        }
        $ended = $this->api->endProof($personId, $proofId, new EndProofRequest(FormInput::text($request, 'reason')), $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endProof', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]), 'Proof ended.');
    }
}
