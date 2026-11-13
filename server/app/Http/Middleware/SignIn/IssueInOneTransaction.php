<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Support\SignIn\TokenAddressCall;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token address runs in one transaction (docs/design.md API-14, API-15, R60): the claim on a code
 * or a renewal value and the tokens issued for it commit together, and any answer but tokens issued, an
 * OAuth refusal or a server fault alike, rolls both back, so the client can present the value again.
 *
 * What must outlast a refused call is done after the rollback, each in a transaction of its own: the
 * end of a sign-in session whose code or renewal value came back after tokens were committed for it.
 * When the library's store found the value's session over its brake, that answer replaces the library's
 * ({@see TokenAddressCall}).
 */
final readonly class IssueInOneTransaction
{
    /**
     * @param  ConnectionInterface  $database  The database.
     * @param  TokenAddressCall  $call  What the stores found during the call.
     * @param  SignInSessions  $sessions  Ends a session.
     */
    public function __construct(
        private ConnectionInterface $database,
        private TokenAddressCall $call,
        private SignInSessions $sessions,
    ) {}

    /**
     * Run the token address in one transaction.
     *
     * @param  Request  $request  The call to the token address.
     * @param  Closure(Request): Response  $next  Passport's token address.
     *
     * @throws \Throwable What the library, the commit or the rollback threw.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->call->take();
        $this->database->beginTransaction();
        try {
            $response = $next($request);
        } catch (\Throwable $thrown) {
            $this->database->rollBack();
            $this->afterwards();

            throw $thrown;
        }
        if ($response->isSuccessful()) {
            $this->database->commit();
        } else {
            $this->database->rollBack();
        }

        return $this->afterwards() ?? $response;
    }

    /**
     * End the sessions noted, and give the answer noted, once the call's transaction has ended.
     */
    private function afterwards(): ?Response
    {
        $noted = $this->call->take();
        foreach ($noted['ends'] as [$session, $reason]) {
            $this->sessions->end($session, $reason);
        }

        return $noted['refusal'];
    }
}
