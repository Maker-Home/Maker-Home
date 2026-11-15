<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\Services\SignIn\SessionSignInStore;
use App\Support\LocalPath;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;

/**
 * `GET /portal/security/secondFactors/done`: Done on the second factors pages (docs/design.md SEC-2,
 * R227). A sign-in that was told a set-up is due keeps the page the person asked for under the session
 * key {@see AFTER_SET_UP} and leads here first; Done takes that page, once, and goes on to it. With no page
 * kept, or one that is not a path on the frontend, it goes back to the page of the second factors. Whether a set-up is
 * still due is the server's to say, on the next call that needs a role's powers: Done never asks it.
 */
final readonly class FinishSecondFactors
{
    /** The session key under which a sign-in keeps the page to go on to once a set-up is done. */
    public const string AFTER_SET_UP = SessionSignInStore::AFTER_SET_UP;

    /**
     * @param  Session  $session  Where the page waits.
     * @param  UrlGenerator  $urls  The page of the second factors.
     */
    public function __construct(
        private Session $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * Go on to the page kept, or back to the page of the second factors.
     */
    public function __invoke(): RedirectResponse
    {
        $kept = $this->session->pull(self::AFTER_SET_UP);

        return new RedirectResponse(is_string($kept) && LocalPath::is($kept) ? $kept : $this->urls->route('portal.secondFactors'), 303);
    }
}
