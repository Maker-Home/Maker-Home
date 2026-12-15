<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Http\Resources\FrontendSignIn\PasskeySignInChallenge;
use App\Services\SignInPages\SignInFlows;
use Illuminate\Http\Request;

/**
 * Begin a sign-in with a passkey alone, for the browser whose handle the call states (docs/design.md
 * SEC-70, API-13, D199): the options of a passkey challenge for the browser's passkey call, which the
 * frontend's sign-in page asks for each time it is drawn.
 *
 * The challenge names nobody, allows every discoverable passkey made at the frontend's address and
 * requires user verification. It is kept in the browser's session at the server for its one answer, in
 * place of one begun before, and lasts as long as the sign-in page waits. Nothing is checked or counted,
 * and nobody is signed in: the answer is sent by {@see SignInWithPasskey}.
 */
final readonly class BeginPasskeySignIn
{
    /**
     * @param  SignInFlows  $flows  The sign-in flows the server's pages run.
     */
    public function __construct(private SignInFlows $flows) {}

    /**
     * Begin it.
     *
     * @param  Request  $request  The call, on the browser's session.
     *
     * @throws \JsonException When the passkey options cannot be written as JSON.
     */
    public function __invoke(Request $request): PasskeySignInChallenge
    {
        return PasskeySignInChallenge::of($this->flows->beginPasskey($request));
    }
}
