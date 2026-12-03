<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Proofs;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProofTypeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/proofTypes/{proofTypeId}`: rename a type of proof for a lower price (docs/design.md MEM-23, changeProofType),
 * and go back to the list. The proofs and discounts that name it show its new name from then on. A refusal
 * goes back to the form with the API's words and the name as it was typed. It goes with the version tag of
 * the type's row as the list drew it ({@see RecordTags}).
 */
final readonly class RenameProofType
{
    /** The form's name on its page. */
    public const string FORM = 'rename';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form's page.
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
     * @param  Request  $request  The form, with `name`.
     * @param  string  $proofTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $proofTypeId): RedirectResponse
    {
        $form = $this->urls->route('admin.proofTypes.rename', ['proofTypeId' => $proofTypeId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProofType', self::FORM, $form);
        }
        $renamed = $this->api->changeProofType($proofTypeId, new ChangeProofTypeRequest(FormInput::text($request, 'name')), $etag);
        if ($renamed instanceof Refusal) {
            return $this->outcome->refused($request, $renamed, 'changeProofType', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('admin.proofTypes.index'), 'The proof type was renamed.');
    }
}
