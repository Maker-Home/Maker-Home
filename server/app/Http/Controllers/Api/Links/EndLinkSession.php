<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Links;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * End the single-purpose link's token in use, and its session (docs/design.md API-15, API-19, SEC-32):
 * a page a link opened drops its token once the one thing is done, or when the person leaves a shared
 * device, and the token and its session stop at once. Every link's token may call it, one that stands for
 * an address and names no person as well as one that names a person, and it ends the caller's own session
 * alone, so its path names no record. A link's later exchange makes a session of its own, which this
 * leaves alone.
 */
final readonly class EndLinkSession
{
    /**
     * @param  SignInSessionRepository  $sessions  Ends the session.
     */
    public function __construct(private SignInSessionRepository $sessions) {}

    /**
     * End it.
     *
     * @param  Request  $request  The call, which carries its token.
     *
     * @throws \LogicException When no token came, or its session is not live, which the steps before never
     *                         let through.
     */
    public function __invoke(Request $request): null
    {
        $id = Caller::of($request)->signInSessionId ?? throw new \LogicException('A link\'s scope is carried by a token: the scope step refuses a call without one.');
        $session = $this->sessions->findLive($id->value) ?? throw new \LogicException('The caller was identified by a live session.');
        $this->sessions->end($session, SignInSessionEnd::SignedOut);

        return null;
    }
}
