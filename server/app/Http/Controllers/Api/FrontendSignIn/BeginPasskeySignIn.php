<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSignIn;

use App\Http\Resources\FrontendSignIn\PasskeySignInChallenge;
use App\Services\SignInPages\SignInFlows;
use Illuminate\Http\Request;

/**
 * Begin a sign-in with a passkey alone, for the browser whose handle the call states
 * (SEC-70, API-13): the options of a passkey challenge for the browser's passkey call, asked for each
 * time a sign-in is offered.
 *
 * The challenge names nobody, allows every discoverable passkey made at the frontend's address and
 * requires user verification. It is kept in the browser's session at the server for its one answer, in
 * place of one begun before, and lasts as long as the sign-in page waits. Nothing is checked or counted,
 * and nobody is signed in: the answer is sent by `signInWithPasskey`.
 */
final readonly class BeginPasskeySignIn
{
    /**
     * @param  SignInFlows  $flows  The sign-in flows.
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
