<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions/personalTokens/{personalTokenId}`: revoke one of one's own personal tokens,
 * which stops working at once (`revokePersonalToken`, docs/design.md API-18, POR-16).
 */
final readonly class RevokePersonalToken
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose token it is.
     * @param  AdminAnswers  $answers  Back to the sessions.
     * @param  RefusalsForPeople  $refusals  The refusal when the token in use cannot be read.
     * @param  UrlGenerator  $urls  The sessions' page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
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
        $backTo = $this->urls->route('admin.sessions.index');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->back($this->refusals->forPerson($token ?? SessionRefusals::unreadable(), 'readCurrentToken'), $request, $backTo, ShowSessions::revokeForm($personalTokenId));
        }
        $revoked = $this->api->revokePersonalToken($token->person->id, $personalTokenId);
        if ($revoked instanceof Refusal) {
            return $this->answers->actionRefused($revoked, 'revokePersonalToken', ['personId' => $token->person->id, 'personalTokenId' => $personalTokenId], $request, $backTo, ShowSessions::revokeForm($personalTokenId));
        }

        return $this->answers->shown($this->urls->route('admin.sessions.index'), 'tokensList');
    }
}
