<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignInPages\LinkType;
use App\Http\Requests\SignInPages\AddressRequest;
use App\Http\Requests\SignInPages\PageRequest;
use App\Http\Requests\SignInPages\PasswordSignInRequest;
use App\Http\Requests\SignInPages\SecondFactor\PasskeyAnswerRequest;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInPageChallenges;
use App\Services\SignInPages\SignIns;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SignInPages\SignInOutcome;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * The sign-in page (docs/design.md API-13, API-14, SEC-16, SEC-20, SEC-70): a passkey first, then a
 * password, with the ways to a reset and to an emailed link, whose form is a page of its own.
 *
 * A passkey's challenge is made each time the page is drawn, kept in the browser's session for its one
 * answer and handed to the pages' passkey script in an attribute of its form; on a page reached by an IP
 * address, where a browser refuses passkeys, no button is drawn and no challenge made. The forms are
 * offered to every address alike, and each runs its flow ({@see SignInFlows}), which a
 * first-party frontend's operations run too: a password is checked with the same work whether or not the
 * address is on file, and a refusal never says which part was wrong; a right password shorter than the
 * account now asks signs nobody in, and the page says so and offers the link that sets a new one. Asking
 * for a link answers at once, the same for every address; the link signs in the browser that opens it,
 * and lands on the first-party frontend that sent the browser here, where one did ({@see LinkLandings}).
 * Once signed in, the browser goes back to the authorization address that sent it here, which returns
 * the code to the client. While a step of signing in asks a check of the caller (SEC-15), the password
 * form and the form that asks for a link draw it, and the flow refuses either without a passing answer
 * ({@see SignInPageChallenges}).
 */
final readonly class SignInPage extends SignInPageController
{
    /** What a wrong address or password is told: never which. */
    public const string WRONG = SignInFlows::WRONG;

    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignIns  $signIns  The browser's sign-in, for a browser already signed in.
     * @param  SignInFlows  $flows  Signs in with a password, and asks for a link.
     * @param  LinkLandings  $landings  The frontend that sent the browser here.
     * @param  SignInPageChallenges  $challenges  The check the forms draw.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignIns $signIns,
        private SignInFlows $flows,
        private LinkLandings $landings,
        private SignInPageChallenges $challenges,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * The page; a browser already signed in goes on where it was sent from.
     *
     * @param  Request  $request  The request, with the browser's session.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->signIns->current() !== null) {
            return $this->onTo($this->signIns->returnUrl($request));
        }

        $passkeys = ! self::isNumberAddress($request->getHost());
        $options = $passkeys ? json_encode($this->flows->beginPasskey($request), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null;

        return $this->page('signIn.signIn', [
            'passkeyOptions' => $options,
            'passkeyScript' => SecondFactorPagesUrls::passkeyScript(),
            'challenge' => $this->challenges->for($request),
        ]);
    }

    /**
     * The page that asks for a sign-in link, the sign-in page's other way: one field, the address.
     *
     * @param  Request  $request  The request.
     */
    public function linkForm(Request $request): Response
    {
        return $this->page('signIn.link', ['challenge' => $this->challenges->for($request)]);
    }

    /**
     * Sign in with a passkey, answering the challenge the page made.
     *
     * @param  PasskeyAnswerRequest  $form  The browser's answer.
     *
     * @throws \RuntimeException When a change of the person's factors holds their lock past the wait.
     */
    public function passkey(PasskeyAnswerRequest $form): RedirectResponse
    {
        $outcome = $this->flows->byPasskey($form, $form->answer());
        if ($outcome instanceof RefusalResponse) {
            $outcome = $outcome->refusal;
        }
        if (! $outcome instanceof SignInOutcome) {
            return $this->backTo(SignInPagesUrls::SIGN_IN, ['passkey' => $outcome->message]);
        }

        return $this->onTo($outcome->next);
    }

    /**
     * Sign in with a password.
     *
     * @param  PasswordSignInRequest  $form  The address and the password.
     */
    public function password(PasswordSignInRequest $form): RedirectResponse
    {
        $outcome = $this->flows->byPassword($form, $form->address(), $form->password(), $form->challengeAnswer());
        if ($outcome instanceof RefusalResponse) {
            $outcome = $outcome->refusal;
        }
        if (! $outcome instanceof SignInOutcome) {
            $kept = ['address' => $this->flows->addressOf($form->address())];

            return $outcome->code === RefusalCode::PasswordTooShort
                ? $this->tooShort(SignInPagesUrls::SIGN_IN, 'password', $kept)
                : $this->backTo(SignInPagesUrls::SIGN_IN, ['password' => $outcome->message], $kept);
        }

        return $this->onTo($outcome->next);
    }

    /**
     * Ask for a sign-in link.
     *
     * @param  AddressRequest  $form  The address.
     */
    public function link(AddressRequest $form): RedirectResponse
    {
        $asked = $this->flows->askLink($form, $form->address(), LinkType::SignIn, $this->landings->sentFrom($form), $form->challengeAnswer());
        if ($asked !== true) {
            $refusal = $asked instanceof Refusal ? $asked : $asked->refusal;

            return $this->backTo(SignInPagesUrls::LINK_REQUEST, [PageRequest::CHALLENGE_FIELD => $refusal->message], ['address' => $form->address()]);
        }

        return $this->onTo(SignInPagesUrls::LINK_SENT);
    }

    /**
     * What every request for a link is told.
     */
    public function linkSent(): Response
    {
        return $this->page('signIn.linkSent');
    }

    /**
     * Whether a host is an IP address, where a browser refuses passkeys (a development machine reached
     * by its address).
     *
     * @param  string  $host  The host the browser used, an IPv6 address within brackets.
     */
    private static function isNumberAddress(string $host): bool
    {
        return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
    }
}
