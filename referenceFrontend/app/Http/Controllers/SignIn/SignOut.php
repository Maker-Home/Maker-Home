<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\BadgeSignOut;
use App\Services\SignIn\SignInFlow;
use App\Services\SignIn\SignInFormPage;
use App\Support\Admin\RespondsWith;
use App\Support\LocalPath;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sign-out`: sign this browser out at the server and forget its session here, then go to the
 * public home page (docs/design.md SEC-21). The server is asked every time, whether or not anyone is
 * signed in here. It is a form, so the forgery check stands in front of it. Where the server could not
 * be told, the browser goes instead to the sign-in page, which says so, kept for that one request
 * ({@see SignInFormPage::SIGN_OUT_NOT_FINISHED}); the browser's handle is forgotten then, so it is not
 * signed back in by itself. Each address it sends the
 * browser to is a path, so no Host the request named reaches it.
 *
 * A form that names a page to come back to in `returnTo`, a path on the frontend, goes on to the sign-in
 * form instead, which comes back to that page: the way on from a page the server refused because it no
 * longer knows the browser's sign-in (`signInNeeded`, the refusal component).
 *
 * A form that names this phone's badge enrollment has it revoked first ({@see BadgeSignOut}).
 *
 * Every answer tells the browser to clear what it kept of this site (`Clear-Site-Data: "cache"`,
 * docs/design.md SEC-62), so the pages one person read are not left for the next person at a shared
 * computer. It clears the cache alone: the sign-out deals with its own cookies and with what the portal
 * keeps on the device.
 */
#[RespondsWith(PageReason::SignOut)]
final readonly class SignOut
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  UrlGenerator  $urls  The home page's address.
     * @param  BadgeSignOut  $badge  Revokes this phone's badge.
     * @param  FormOutcome  $outcome  Where what the sign-out could not do is kept for the next page.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private BadgeSignOut $badge,
        private FormOutcome $outcome,
    ) {}

    /**
     * The header that clears what the browser kept of this site, and its one directive.
     *
     * @var array<string, string>
     */
    public const array CLEAR_CACHE = ['Clear-Site-Data' => '"cache"'];

    /** The form's field that names the page to sign in again for. */
    public const string RETURN_TO = 'returnTo';

    /**
     * The id of the one sign-out form the page shell draws outside every other form, which a button drawn
     * anywhere on the page sends by its `form` attribute (<x-refusal>), so no form ever stands inside another.
     */
    public const string FORM_ID = 'mhSignOut';

    /**
     * Sign out.
     *
     * @param  Request  $request  The form, which may name a page to sign in again for and this phone's
     *                            badge enrollment.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $this->badge->revokeNamedIn($request);
        if (! $this->signIn->signOut()) {
            $this->outcome->keep(SignInFormPage::SIGN_OUT_NOT_FINISHED, ['notFinished' => 'yes']);

            return new RedirectResponse($this->urls->route('signIn.start', [], false), 303, self::CLEAR_CACHE);
        }
        $returnTo = $request->request->get(self::RETURN_TO);
        if (is_string($returnTo) && LocalPath::is($returnTo)) {
            return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $returnTo], false), 303, self::CLEAR_CACHE);
        }

        return new RedirectResponse($this->urls->route('public.home', [], false), 302, self::CLEAR_CACHE);
    }
}
