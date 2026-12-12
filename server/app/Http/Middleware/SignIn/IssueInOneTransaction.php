<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Support\SignIn\TokenEndpointCall;
use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token address runs in one transaction (docs/design.md API-14, API-15, R60): the claim on a code
 * or a renewal value and the tokens issued for it commit together, and any answer but tokens issued, an
 * OAuth refusal or a server fault alike, rolls both back, so the client can present the value again.
 *
 * The transaction is bounded by the wall clock as well as by the request's time limit, which counts no
 * wait on the database: each statement in it, and each wait for a lock, ends after
 * {@see DATABASE_WAIT_SECONDS}, local to the transaction, so a call stuck on the database rolls back and
 * spends nothing long before the frontend stops waiting for its answer, and the renewal value it sent
 * is still the one to send again.
 *
 * What must outlast a refused call is done after the rollback, each in a transaction of its own: the
 * end of a sign-in session whose code or renewal value came back after tokens were committed for it.
 * When the library's store found the value's session over its brake, that answer replaces the library's
 * ({@see TokenEndpointCall}).
 */
final readonly class IssueInOneTransaction
{
    /**
     * The most one statement of the call, or one wait for a lock, may take, in seconds: well below the
     * frontend's wait for the token address, since a call makes a handful of statements.
     */
    public const int DATABASE_WAIT_SECONDS = 10;

    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     * @param  TokenEndpointCall  $call  What the stores found during the call.
     * @param  SignInSessionRepository  $sessions  Ends a session.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TokenEndpointCall $call,
        private SignInSessionRepository $sessions,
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
        $this->connections->connection()->beginTransaction();
        try {
            foreach (['statement_timeout', 'lock_timeout'] as $setting) {
                $this->connections->connection()->select('SELECT set_config(?, ?, true)', [$setting, (self::DATABASE_WAIT_SECONDS * 1000).'ms']);
            }
            $response = $next($request);
        } catch (\Throwable $thrown) {
            $this->connections->connection()->rollBack();
            $this->afterwards();

            throw $thrown;
        }
        if ($response->isSuccessful()) {
            $this->connections->connection()->commit();
        } else {
            $this->connections->connection()->rollBack();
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
