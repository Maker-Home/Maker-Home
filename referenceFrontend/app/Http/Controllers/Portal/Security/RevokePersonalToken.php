<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/personal-tokens/{personalTokenId}`: revoke one of one's own personal tokens,
 * which stops working at once (docs/design.md POR-16, API-18, `revokePersonalToken`), behind an "are you
 * sure" on its row. It acts in place: the page's list of tokens is drawn again without it, and a refusal is
 * drawn at the top of that list in the API's words.
 */
final readonly class RevokePersonalToken
{
    /** The form's name on the security page. */
    public const string FORM = 'tokens';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose token it is.
     * @param  FormOutcome  $outcome  Back to the security page.
     * @param  UrlGenerator  $urls  The security page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Revoke the token.
     *
     * @param  Request  $request  The form.
     * @param  string  $personalTokenId  The personal token's id.
     */
    public function __invoke(Request $request, string $personalTokenId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $revoked = $this->api->revokePersonalToken($token->person->id, $personalTokenId);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokePersonalToken', self::FORM, $backTo, ['personId' => $token->person->id, 'personalTokenId' => $personalTokenId]);
        }

        return $this->outcome->shown($request, $backTo, ShowSecurity::TOKENS);
    }
}
