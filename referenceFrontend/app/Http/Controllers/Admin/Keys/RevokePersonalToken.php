<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/keys/people/{personId}/personal-tokens/{personalTokenId}`: revoke a person's personal
 * token from the Personal tokens section of the page of keys (`revokePersonalToken`, docs/design.md
 * API-18): it stops working at once, and its person is told. It is behind an "are you sure" on the
 * token's row, and the browser goes back to the page of keys as it was pressed on, its pages included
 * ({@see RefererPage}), where the section is drawn again in place. A refusal is said in the API's words,
 * in a line under the token's row.
 */
final readonly class RevokePersonalToken
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The page of keys.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Revoke the token.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The token's person, from the path.
     * @param  string  $personalTokenId  The personal token's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $personalTokenId): RedirectResponse
    {
        $keys = $this->urls->route('admin.keys.index');
        $backTo = RefererPage::at($request, $keys) ?? $keys;
        $revoked = $this->api->revokePersonalToken($personId, $personalTokenId);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokePersonalToken', ListIntegrationKeys::revokeForm($personalTokenId), $backTo, ['personId' => $personId, 'personalTokenId' => $personalTokenId]);
        }

        return $this->outcome->shown($request, $backTo, 'personalTokensList');
    }
}
