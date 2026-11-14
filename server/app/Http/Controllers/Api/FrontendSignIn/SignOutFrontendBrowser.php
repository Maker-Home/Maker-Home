<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Services\SignInPages\SignIns;
use Illuminate\Http\Request;

/**
 * Sign the browser a first-party frontend calls for out (docs/design.md SEC-21, API-13, API-15): the
 * sign-in session the stated handle's browser is signed in to ends, and every token issued under it with
 * it, and the browser's session starts afresh under a new handle, as signing out on the server's page does.
 *
 * The browser keeps its marks of the addresses it signed in with, so a person signing back in is still
 * known there. The person's other sessions and their personal tokens go on. The answer is the same where
 * the browser was not signed in, so a frontend signs out every time and never needs to know first.
 */
final readonly class SignOutFrontendBrowser
{
    /**
     * @param  SignIns  $signIns  Signs the browser out, as the server's pages do.
     */
    public function __construct(private SignIns $signIns) {}

    /**
     * Sign it out.
     *
     * @param  Request  $request  The call, on the browser's session.
     */
    public function __invoke(Request $request): null
    {
        $this->signIns->signOut($request);

        return null;
    }
}
