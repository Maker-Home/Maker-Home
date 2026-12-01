<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions/people/{personId}/personalTokens/{personalTokenId}`: revoke one of another
 * person's personal tokens, which stops working at once and of which the person is told
 * (`revokePersonalToken`, docs/design.md API-18), behind an "are you sure" on its row of the person's
 * Sign-ins and tokens card, which the browser goes back to. A refusal is drawn at the top of the card in
 * the API's words.
 */
final readonly class RevokePersonPersonalToken
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Revoke the token.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $personalTokenId  The personal token's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $personalTokenId): RedirectResponse
    {
        $backTo = $this->pages->person($personId, OpenedFrom::keptOrSent($request));
        $revoked = $this->api->revokePersonalToken($personId, $personalTokenId);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokePersonalToken', PersonSignIns::FORM, $backTo, ['personId' => $personId, 'personalTokenId' => $personalTokenId]);
        }

        return $this->outcome->done($request, $backTo, 'The token was revoked. It no longer works.');
    }
}
