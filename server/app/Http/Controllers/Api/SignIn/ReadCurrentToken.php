<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\SignIn\SignInFactor;
use App\Http\Resources\SignIn\CurrentToken;
use App\Http\Resources\SignIn\FactorProof;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Http\Request;

/**
 * Read what the server holds about the token in use (docs/design.md API-15, SSO-14, SEC-21): who it
 * stands for, its client, its scope and times, when each factor was last proven in its sign-in session,
 * and whether the person's roles count now. The token is never in a path, so it is the current one.
 * Whether the roles count is the permission function's own answer ({@see RolePowers}), so the token
 * never says they are live where a call a role allows would be told a second factor is needed.
 */
final readonly class ReadCurrentToken
{
    /**
     * @param  SignInSessions  $sessions  Until when the roles count in the session.
     * @param  RolePowers  $powers  Whether they count for the caller now.
     */
    public function __construct(
        private SignInSessions $sessions,
        private RolePowers $powers,
    ) {}

    /**
     * The token in use.
     *
     * @param  Request  $request  The call, which carries its token.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(Request $request): CurrentToken
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.own is for a person: the permission step refuses a call without a token.');
        $session = $token->session;
        $personal = $session->isPersonalToken();
        $browser = $session->isBrowser();
        $factors = [];
        foreach (SignInFactor::cases() as $factor) {
            $at = $session->provenAt($factor);
            if ($at !== null) {
                $factors[] = new FactorProof($factor, $at);
            }
        }
        $powersUntil = $browser && $this->powers->areLive(Caller::of($request)) ? $this->sessions->rolePowersUntil($session) : null;
        $clientId = ! $browser || $token->clientId === null ? null : PublicId::fromText($token->clientId);

        return new CurrentToken(
            $session->signedInPerson()->publicId(),
            $clientId instanceof PublicId ? $clientId : null,
            $personal ? $session->publicId() : null,
            $token->scopes[0],
            $token->issuedAt,
            $token->expiresAt,
            $browser ? $session->publicId() : null,
            $factors,
            $powersUntil !== null,
            $powersUntil,
        );
    }
}
