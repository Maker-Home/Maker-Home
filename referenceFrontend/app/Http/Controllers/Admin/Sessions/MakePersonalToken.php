<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\MakePersonalTokenRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\SessionRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/sessions/personalTokens`: make a personal token for one's own scripts
 * (`makePersonalToken`, docs/design.md API-18, D188), which asks for a reauthentication each time. The token is
 * shown on the page that answers this request and on no other: it is never put in the session, a log
 * line or a later page.
 */
final readonly class MakePersonalToken
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whose token it is.
     * @param  AdminAnswers  $answers  Back to the sessions.
     * @param  UrlGenerator  $urls  The page the form is on.
     * @param  RefusalsForPeople  $refusals  The refusal when the token in use cannot be read.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * Make the token and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.sessions.index');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->back($this->refusals->forPerson($token ?? SessionRefusals::unreadable(), 'readCurrentToken'), $request, $backTo, ShowSessions::TOKEN_FORM);
        }
        $made = $this->api->makePersonalToken($token->person->id, new MakePersonalTokenRequest(FormInput::text($request, 'name')));
        if ($made instanceof Refusal) {
            return $this->answers->actionRefused($made, 'makePersonalToken', ['personId' => $token->person->id], $request, $backTo, ShowSessions::TOKEN_FORM);
        }

        return new Response($this->views->make('admin.sessions.made', ['made' => $made])->render(), 201);
    }
}
