<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/second-factors/recovery-codes`: make a new set of one's own recovery codes, in
 * place of the set one had (docs/design.md SEC-2, `makeRecoveryCodes`), which asks a reauthentication each
 * time: the reauthentication is asked and the press sent again once it is given ({@see FormOutcome::refused()}). It
 * is also how a person whose codes never reached them, the answer that carried them lost on its way, gets
 * a set they can keep. The codes are on the page that answers this press and on no other: they are never
 * put in the session, a log line, an address or a later page, and the page is not stored.
 */
final readonly class MakeRecoveryCodes
{
    /** The form's name on How you sign in, for a refusal shown there. */
    public const string FORM = 'recoveryCodes';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose codes they are.
     * @param  FormOutcome  $outcome  Back to How you sign in, or on to give a reauthentication.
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
     * Make the codes and show them, once.
     *
     * @param  Request  $request  The press.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security.signIn');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $made = $this->api->makeRecoveryCodes($token->person->id);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makeRecoveryCodes', self::FORM, $backTo, ['personId' => $token->person->id]);
        }

        return new Response($this->views->make('portal.secondFactors.codes', [
            'title' => 'New recovery codes',
            'lead' => 'These are your new recovery codes. The ones you had before stop working.',
            'codes' => $made->codes,
        ])->render(), 201);
    }
}
