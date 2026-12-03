<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Proofs;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateProofTypeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/proofTypes`: name a type of proof for a lower price (docs/design.md MEM-23, createProofType),
 * and go back to the list, which shows it. The form carries the idempotency key its page drew, so a second press, or a press
 * again after an answer whose outcome is not known, makes no second type (API-4, R64). A refusal goes
 * back to the form with the API's words and the name as it was typed.
 */
final readonly class CreateProofType
{
    /** The form's name on its page. */
    public const string FORM = 'proofType';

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
     * @param  Request  $request  The form, with `name` and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $made = $this->api->createProofType(new CreateProofTypeRequest(FormInput::text($request, 'name')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createProofType', self::FORM, $this->urls->route('admin.proofTypes.create'));
        }

        return $this->outcome->done($request, $this->urls->route('admin.proofTypes.index'), 'The proof type was added.');
    }
}
