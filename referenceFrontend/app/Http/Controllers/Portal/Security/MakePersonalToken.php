<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\MakePersonalTokenRequest;
use App\ApiClient\MakePersonalTokenRequestScopes;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/personalTokens`: make a personal token for one's own scripts (docs/design.md
 * POR-16, API-18, `makePersonalToken`), which asks for a reauthentication each time: the browser is sent to
 * give one and the form is offered to send again once it is given (App\Services\Admin\Reauthentications). The
 * token is shown on the page that answers this request and on no other: it is never put in the session,
 * a log line or a later page, and the page is not stored (SEC-62).
 *
 * What it can do is the form's choice: everything the person can do, which sends no scopes, or only what
 * they choose, which sends the entry each area's select names (a changing entry includes its area's
 * reading, so it is sent alone) and each entry ticked beside them, the admin work. A choice of no area is
 * refused here, before anything is sent, and the server's refusals of an entry come back at the same field.
 */
final readonly class MakePersonalToken
{
    /** The form's name on the security page. */
    public const string FORM = 'makeToken';

    /** The field that says whether the token does everything or only what is chosen. */
    public const string CHOICE = 'choice';

    /** The value of the choice that limits the token to what is chosen. */
    public const string CHOSEN = 'chosen';

    /** The value of the choice that lets the token do everything. */
    public const string EVERYTHING = 'everything';

    /** The selects of the areas, each named by its area and sending the entry chosen, or nothing. */
    public const string AREAS = 'areas';

    /** The entries ticked beside the areas, the admin work. */
    public const string INCLUDE = 'include';

    /** The field the choice's refusals are drawn at, as the server names it. */
    public const string SCOPES = 'scopes';

    /** What a choice of no area is told. */
    public const string NO_AREA = 'Choose at least one area, or Everything you can do.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose token it is.
     * @param  FormOutcome  $outcome  Back to the security page, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  The security page.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  A refusal of the form's own, back beside it.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Make the token and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $scopes = self::scopes($request);
        if ($scopes instanceof ShownRefusal) {
            $this->feedback->refused($scopes, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->makePersonalToken($token->personId, new MakePersonalTokenRequest(FormInput::text($request, 'name'), $scopes));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makePersonalToken', self::FORM, $backTo, ['personId' => $token->personId]);
        }

        return new Response($this->views->make('portal.security.made', ['made' => $made])->render(), 201);
    }

    /**
     * What the token may do, as the form chose it: nothing sent for everything, or the entries chosen.
     *
     * @param  Request  $request  The form.
     * @return list<MakePersonalTokenRequestScopes>|Omitted|ShownRefusal A refusal where no area is chosen or
     *                                                                   a value is not one of the choices.
     */
    private static function scopes(Request $request): array|Omitted|ShownRefusal
    {
        if (FormInput::text($request, self::CHOICE) !== self::CHOSEN) {
            return Omitted::Field;
        }
        $areas = array_values(array_filter(FormInput::named($request, self::AREAS), static fn (string $value): bool => $value !== ''));
        if ($areas === []) {
            return new ShownRefusal('malformed', self::NO_AREA, [self::SCOPES => self::NO_AREA]);
        }
        $chosen = [];
        foreach ([...$areas, ...FormInput::values($request, self::INCLUDE)] as $value) {
            $entry = MakePersonalTokenRequestScopes::tryFrom($value);
            if ($entry === null || $entry === MakePersonalTokenRequestScopes::Everything) {
                return new ShownRefusal('malformed', 'Choose one of the choices for each area.', [self::SCOPES => 'Choose one of the choices for each area.']);
            }
            $chosen[$entry->value] = $entry;
        }

        return array_values($chosen);
    }
}
