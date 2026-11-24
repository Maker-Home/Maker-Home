<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Services\SignIn\SignInSessionService;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Http\Request;

/**
 * Revoke the token in use (docs/design.md API-15): it and its renewal value end now, and the sign-in
 * session it belongs to goes on.
 */
final readonly class RevokeCurrentToken
{
    /**
     * @param  SignInSessionService  $sessions  Revokes the token.
     */
    public function __construct(private SignInSessionService $sessions) {}

    /**
     * Revoke it.
     *
     * @param  Request  $request  The call, which carries its token.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(Request $request): null
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.mine.delete is for a person: the permission step refuses a call without a token.');
        $this->sessions->revokeToken($token->id);

        return null;
    }
}
