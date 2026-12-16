<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Passkeys;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\DeviceName;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/passkey-set-ups`: begin a passkey's set-up in this browser (docs/design.md
 * POR-16, SEC-2, `beginPasskeySetUp`), from the button on How you sign in
 * (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity). It asks a reauthentication each time,
 * asked as for any portal form ({@see FormOutcome}), and the press is sent again once it is given; a
 * refusal goes back to How you sign in, at the top of its card of second factors. The answer is the one
 * step that makes the passkey: the field Name, filled in already with the short name of this browser
 * ({@see DeviceName}), or with the name the press carries, which is the one typed before a registration
 * was refused, and the form that carries the options the server made for the frontend's own address,
 * untouched, for `public/assets/passkey.js`, which runs the browser's call and sends what it made, with the
 * name, to {@see RegisterPasskey}.
 */
final readonly class BeginPasskey
{
    /** The name of the button that adds one, for a refusal shown in the card of second factors. */
    public const string FORM = 'addPasskey';

    /** The longest name the field takes. */
    public const int LONGEST_NAME = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose passkey it is.
     * @param  FormOutcome  $outcome  Back to How you sign in on a refusal, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  How you sign in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Begin the set-up and draw the step that makes the passkey.
     *
     * @param  Request  $request  The press, with the name typed before where a registration was refused.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security.signIn');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $setUp = $this->api->beginPasskeySetUp($token->person->id);
        if ($setUp instanceof Refusal) {
            return $this->outcome->refused($request, $setUp, 'beginPasskeySetUp', self::FORM, $backTo, ['personId' => $token->person->id]);
        }

        return new Response($this->views->make('portal.passkeys.make', [
            'setUpId' => $setUp->setUpId,
            'options' => $setUp->options,
            'name' => self::nameFor($request),
            'longestName' => self::LONGEST_NAME,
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

    /**
     * The name the field is filled in with: the one the press carries, or else the short name of the
     * browser that sent it, or nothing where the browser does not say what it is.
     *
     * @param  Request  $request  The press.
     */
    private static function nameFor(Request $request): string
    {
        $typed = FormInput::text($request, 'name');
        if ($typed !== '') {
            return $typed;
        }
        $browser = trim((string) $request->userAgent());

        return $browser === '' ? '' : mb_substr(DeviceName::of($browser), 0, self::LONGEST_NAME);
    }
}
