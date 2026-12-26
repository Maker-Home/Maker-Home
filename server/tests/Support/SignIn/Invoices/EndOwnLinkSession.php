<?php

declare(strict_types=1);

namespace Tests\Support\SignIn\Invoices;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * End the session of the token in use: a public stand-in that writes a record through the audit path,
 * so a test reads whom an entry names when a link's token acts.
 *
 * It exists only for the tests.
 */
final readonly class EndOwnLinkSession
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
     * @throws \LogicException When the call came with no token or its session is not live.
     */
    public function __invoke(Request $request): null
    {
        $id = Caller::of($request)->signInSessionId ?? throw new \LogicException('The stand-in is called with a token.');
        $session = $this->sessions->findLive($id->value) ?? throw new \LogicException('The token\'s session is live.');
        $this->sessions->end($session, SignInSessionEnd::Revoked);

        return null;
    }
}
