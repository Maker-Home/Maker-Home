<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\AuthenticationWay;
use App\ApiClient\BeginSecondFactorStepRequest;
use App\ApiClient\FrontendSignInState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SecondFactorStepType;
use App\ApiClient\UnexpectedAnswer;
use App\Enums\SignInRefusal;
use App\Http\Controllers\SignIn\SignInWithPassword;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The frontend's page for the step after the first factor (docs/design.md SEC-2, SEC-59, SEC-61, D199):
 * a sign-in whose password was right, or a link that was pressed, waits there for a code from an
 * authenticator app, a recovery code or a passkey of this address.
 *
 * The page decides nothing. It begins the step (`beginSecondFactorStep`) each time it is drawn, so a
 * passkey has a challenge good for one answer, draws the ways the answer gives, the passkey first and
 * then the code, and says what the answer says of passkeys made at another address. It sends the browser on
 * only on the state an operation answers: on to finish the sign-in when it is signed in, on to the new
 * password page when a link's step needs one, and nowhere else. Nothing is kept in the session: a
 * refused answer is drawn on the page that answers the press, with its fields empty. A refusal of this
 * site's own key (`permissionMissing`) is the sign-in form's own page for it, the one page every sign-in
 * page answers it with. Every page here is marked not to be stored, since it carries a passkey's challenge.
 */
final readonly class SecondFactorStepPage
{
    /** Where a signed-in browser goes on to: the sign-in form's finish, which asks for the one-time code. */
    public const string FINISH = '/sign-in/finish';

    /** Where a link's step goes on to when the new password is needed: the link pages' form. */
    public const string NEW_PASSWORD = '/sign-in/new-password';

    /** Where a person starts again: the sign-in form. */
    public const string START_AGAIN = '/sign-in';

    /** The step page's own address, with its step in the query. */
    public const string URL = '/sign-in/second-factor';

    /** The ways the page draws a form for; the page's view sets where each stands. */
    private const array DRAWN = [AuthenticationWay::PasskeyOrSecurityKey, AuthenticationWay::AuthenticatorCode, AuthenticationWay::RecoveryCode];

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * Begin the step and draw it, or send the browser on where the step's state says.
     *
     * @param  Request  $request  The request, for the address the browser used, and the query that says
     *                            which form is open: `way=recoveryCode` for the recovery code's, and `lost=1`
     *                            for what to do about a lost factor.
     * @param  SecondFactorStepType  $step  Which step.
     * @param  ?ShownRefusal  $refused  A refusal of the answer just sent, shown above the ways, the page
     *                                  then answering with its status; null for none.
     * @param  ?AuthenticationWay  $answeredWith  The way the answer just sent came, whose form is drawn open again; null for none.
     *
     * @throws UnexpectedAnswer When the API answers outside its contract.
     */
    public function draw(Request $request, SecondFactorStepType $step, ?ShownRefusal $refused = null, ?AuthenticationWay $answeredWith = null): Response|RedirectResponse
    {
        if ($refused !== null && $refused->knownCode() === RefusalCode::PermissionMissing) {
            return $this->stopped($refused, $step);
        }
        $begun = $this->api->beginSecondFactorStep(new BeginSecondFactorStepRequest($step));
        if ($begun instanceof Refusal) {
            return $this->stopped($this->refusals->forPerson($begun, 'beginSecondFactorStep'), $step);
        }
        $next = self::nextUrl($begun->state);
        if ($next !== null) {
            return self::sendOn($next);
        }
        $ways = array_values(array_filter(
            array_map(static fn (AuthenticationWay|string $way): ?AuthenticationWay => $way instanceof AuthenticationWay ? $way : AuthenticationWay::tryFrom($way), $begun->ways),
            static fn (?AuthenticationWay $way): bool => $way !== null && in_array($way, self::DRAWN, true),
        ));
        $passkey = in_array(AuthenticationWay::PasskeyOrSecurityKey, $ways, true) && $begun->passkeyOptions !== null;
        $ways = $passkey ? $ways : array_values(array_filter($ways, static fn (AuthenticationWay $way): bool => $way !== AuthenticationWay::PasskeyOrSecurityKey));
        $recovery = in_array(AuthenticationWay::RecoveryCode, $ways, true);
        $recoveryOpen = $recovery && ($answeredWith === AuthenticationWay::RecoveryCode || $request->query('way') === AuthenticationWay::RecoveryCode->value
            || (! in_array(AuthenticationWay::PasskeyOrSecurityKey, $ways, true) && ! in_array(AuthenticationWay::AuthenticatorCode, $ways, true)));

        return self::unstored(new Response($this->views->make('signIn.secondFactor.step', [
            'step' => $step->value,
            'ways' => $ways,
            'passkeyOptions' => $passkey ? json_encode($begun->passkeyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null,
            'passkeysNotHere' => self::isNumberAddress($request->getHost()),
            'elsewhere' => $begun->elsewhere,
            'refused' => $refused,
            'recoveryOpen' => $recoveryOpen,
            'lostOpen' => $request->query('lost') === '1',
            'address' => static fn (array $query): string => self::URL.'?'.http_build_query(['step' => $step->value] + $query),
            'startAgain' => self::START_AGAIN,
        ])->render(), $refused === null ? 200 : self::statusOf($refused)));
    }

    /**
     * The page for a step that cannot go on: a sign-in that waited too long or whose person may no
     * longer sign in, a link that no longer works, or any other refusal, in the API's words, with the
     * way to start again. Where this site's key may not pass sign-ins on, it is the sign-in form's page
     * for that ({@see SignInWithPassword::refused()}).
     *
     * @param  ShownRefusal  $refusal  Why, as the API said it.
     * @param  SecondFactorStepType  $step  Which step, so that a wait can be tried again.
     */
    public function stopped(ShownRefusal $refusal, SecondFactorStepType $step): Response
    {
        if ($refusal->knownCode() === RefusalCode::PermissionMissing) {
            return self::unstored(SignInWithPassword::refused($this->views, SignInRefusal::KeyMayNotSignIn));
        }
        $ranOut = $refusal->code === RefusalCode::SignInRanOut->value;

        return self::unstored(new Response($this->views->make('signIn.secondFactor.stopped', [
            'refusal' => $refusal,
            'ranOut' => $ranOut,
            'tryAgain' => self::URL.'?'.http_build_query(['step' => $step->value]),
            'startAgain' => self::START_AGAIN,
        ])->render(), self::statusOf($refusal)));
    }

    /**
     * The status a page of a refusal answers with, as the API answered it.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function statusOf(ShownRefusal $refusal): int
    {
        return match ($refusal->knownCode()) {
            RefusalCode::InvalidArgument => 422,
            RefusalCode::NotFound => 404,
            RefusalCode::PermissionMissing => 403,
            RefusalCode::SignInRanOut => 409,
            RefusalCode::OverLimit => 429,
            default => 503,
        };
    }

    /**
     * Where the browser goes on to for a state a step answered.
     *
     * @param  FrontendSignInState|string  $state  The state, as the API answered it.
     * @return ?string The path on this frontend; null where the step still waits, or for a state this
     *                 frontend does not know, which sends nobody anywhere.
     */
    public static function nextUrl(FrontendSignInState|string $state): ?string
    {
        return match ($state) {
            FrontendSignInState::SignedIn => self::FINISH,
            FrontendSignInState::NewPasswordNeeded => self::NEW_PASSWORD,
            default => null,
        };
    }

    /**
     * Send the browser on, by a redirect that a reload does not send again.
     *
     * @param  string  $path  A path on this frontend.
     */
    public static function sendOn(string $path): RedirectResponse
    {
        return self::unstored(new RedirectResponse($path, 303));
    }

    /**
     * Whether a host is a number address, where a browser refuses passkeys (a development machine
     * reached by its address).
     *
     * @param  string  $host  The host the browser used, an IPv6 address within brackets.
     */
    public static function isNumberAddress(string $host): bool
    {
        return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /**
     * An answer marked not to be stored.
     *
     * @template TAnswer of Response|RedirectResponse
     *
     * @param  TAnswer  $response  The answer.
     * @return TAnswer
     */
    private static function unstored(Response|RedirectResponse $response): Response|RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
