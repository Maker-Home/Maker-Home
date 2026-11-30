<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/emailConfirmationLinks`: send the person, again, the link that confirms their address for
 * messages is theirs (docs/design.md SEC-14, sendEmailConfirmationLink), from the home's card of what is
 * left to finish. The API answers the same whether or not a link went, so the home says only that one
 * goes where it can. The form carries the idempotency key its page drew, so a press repeated after an
 * unsure answer sends no second link. A refusal goes back to the card in the API's own words.
 */
final readonly class SendEmailConfirmationLink
{
    /** What the home says once the API has taken the ask. */
    public const string DONE = 'Where your address can be sent one, a link that confirms it is on its way. An older link still works.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose address it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The home's address.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Ask for it.
     *
     * @param  Request  $request  The form, with its idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.home');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowHome::EMAIL_LINK_FORM, $backTo);
        }
        $sent = $this->api->sendEmailConfirmationLink($token->person->id, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendEmailConfirmationLink', ShowHome::EMAIL_LINK_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
