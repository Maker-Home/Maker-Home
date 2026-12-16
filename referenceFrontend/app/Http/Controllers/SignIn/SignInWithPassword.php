<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\ApiClient\OpenedSignInLink;
use App\ApiClient\RefusalCode;
use App\Enums\PageReason;
use App\Enums\SignInRefusal;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\ChallengePages;
use App\Services\SignIn\LinkPages;
use App\Services\SignIn\SignInFlow;
use App\Services\SignIn\SignInFormPage;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\LocalPath;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/password`: pass the address and the password a person typed on to the server
 * (docs/design.md API-13, D199). It checks nothing and keeps nothing: the server decides. Signed in, the
 * browser goes to the page asked for, or to set up a second factor first; with a second factor to give,
 * to the step's page. A temporary password an admin set leads to the page that sets a new password, or to
 * the second factor's step for it first, the link it opened at the server kept as an opened link's page
 * keeps one (SEC-69). Refused on the sign-in page, the form is drawn again with the server's own words,
 * the address put back and the password field empty, and nothing flashed into the session. A refusal of this site's own (its
 * key may not pass sign-ins on, the server unavailable) is the plain page that says so.
 *
 * The form may carry `returnTo`, a path on the frontend: the registration panel's form does
 * (<x-feature::sessions.register.sign-in>), so that a sign-in comes back to the page the panel is on. That path is kept as
 * the page to go to once signed in, through the second factor's step where there is one, and a refusal
 * goes back to it, 303, with the server's words kept for that page under {@see FORM}; the panel draws
 * them above its form, which is empty, since nothing typed is kept. A `returnTo` that is not a path on
 * the frontend is not used, and the form is answered as the sign-in page's own.
 *
 * The form sends the answer to the check it drew while a challenge plugin is on ({@see ChallengePages}),
 * passed on as it came; a missing or failed one is the server's refusal, drawn as any other.
 */
#[RespondsWith(PageReason::SignInSecret)]
final readonly class SignInWithPassword
{
    /** The name a refusal of the registration panel's sign-in is kept under for the page it goes back to. */
    public const string FORM = 'signIn';

    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  Factory  $views  Blade.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  LinkPages  $links  Keeps the link a temporary password opened.
     * @param  SignInFormPage  $page  The sign-in page, drawn again after a refusal.
     */
    public function __construct(
        private SignInFlow $signIn,
        private Factory $views,
        private FormOutcome $outcome,
        private LinkPages $links,
        private SignInFormPage $page,
    ) {}

    /**
     * Pass the form on.
     *
     * @param  Request  $request  The form, with `address` and `password`, and `returnTo` from the panel.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $address = $request->request->get('address');
        $address = is_string($address) ? $address : '';
        $password = $request->request->get('password');
        $returnTo = self::returnTo($request);
        if ($returnTo !== null) {
            $this->signIn->keepReturnTo($returnTo);
        }
        $next = $this->signIn->withPassword($address, is_string($password) ? $password : '', ChallengePages::answer($request));
        if (is_string($next)) {
            return new RedirectResponse($next, 303);
        }
        if ($next instanceof OpenedSignInLink) {
            $this->links->keep(OpenedLink::of($next));

            return new RedirectResponse($next->secondFactorFirst ? LinkPaths::SECOND_FACTOR_FOR_LINK : LinkPaths::NEW_PASSWORD, 303);
        }
        if ($next instanceof ShownRefusal && $returnTo !== null) {
            return $this->outcome->refusedShown($request, $next, self::FORM, $returnTo, []);
        }
        if ($next instanceof ShownRefusal) {
            return $this->page->draw($request, $address, $next, null, $next->knownCode() === RefusalCode::OverLimit ? 429 : 422);
        }

        return self::refused($this->views, $next);
    }

    /**
     * The plain page for a sign-in that could not be finished here, with the status that fits.
     *
     * @param  Factory  $views  Blade.
     * @param  SignInRefusal  $refusal  Why.
     */
    public static function refused(Factory $views, SignInRefusal $refusal): Response
    {
        return new Response($views->make('signIn.refused', ['refusal' => $refusal])->render(), match ($refusal) {
            SignInRefusal::OverLimit => 429,
            SignInRefusal::Unavailable, SignInRefusal::AnswerLost, SignInRefusal::KeyMayNotSignIn => 503,
            default => 400,
        });
    }

    /**
     * The page the form names to come back to, where it names a path on the frontend.
     *
     * @param  Request  $request  The form.
     * @return ?string Null when the form names none, or names an address that is not a path here.
     */
    private static function returnTo(Request $request): ?string
    {
        $returnTo = $request->request->get('returnTo');

        return is_string($returnTo) && LocalPath::is($returnTo) ? $returnTo : null;
    }
}
