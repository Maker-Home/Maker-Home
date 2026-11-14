<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Passkeys;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/passkeys`: the person's own passkeys and security keys, as `readSecondFactors`
 * answers them, each with when it was made and last used, and the form that begins a new one
 * (docs/design.md POR-16, SEC-2, D199). A passkey of another address, made on the server's own sign-in
 * pages, is listed with that address and the sentence that it works only there, and can be removed
 * here. Whether one works here is the API's answer and nothing the page works out.
 *
 * A browser refuses passkeys at an address that is a number, as a development machine may be reached,
 * so the page says so beside the button where the request came to one (section 9 of the sign-in plan).
 */
final readonly class ShowPasskeys
{
    /** The page's title. */
    public const string TITLE = 'Passkeys and security keys';

    /** The name of the form that adds one, for a refusal shown beside it. */
    public const string ADD_FORM = 'addPasskey';

    /** The name of the list's forms, which remove one, for a refusal shown above the list. */
    public const string LIST_FORM = 'passkeys';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose passkeys these are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose host says whether passkeys can work here at all.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $factors = $this->api->readSecondFactors($token->personId);
        if ($factors instanceof Refusal) {
            return $this->answers->refusedPage($factors, 'readSecondFactors', self::TITLE);
        }

        return new Response($this->views->make('portal.passkeys.show', [
            'passkeys' => $factors->passkeys,
            'faults' => FormFaults::fromSession($this->session),
            'numberAddress' => self::isNumberAddress($request),
        ])->render());
    }

    /**
     * Whether the browser reached the frontend by a number address, where it refuses passkeys.
     *
     * @param  Request  $request  The request.
     */
    public static function isNumberAddress(Request $request): bool
    {
        return filter_var(trim($request->getHost(), '[]'), FILTER_VALIDATE_IP) !== false;
    }
}
