<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\CallerIdentifier;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The caller identifier for tests: each bearer token the test names is a caller; any other token is
 * unknown, and no credential is nobody.
 */
final class ScriptedCallerIdentifier implements CallerIdentifier
{
    /** @var array<string, Caller> Token to caller. */
    private array $callers = [];

    /**
     * Make a token stand for a caller.
     *
     * @param  string  $token  The bearer token.
     * @param  Caller  $caller  Who it is.
     */
    public function accept(string $token, Caller $caller): void
    {
        $this->callers[$token] = $caller;
    }

    /**
     * The caller a token stands for.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        $token = $request->bearerToken();
        if ($token === null) {
            return $request->headers->has('Authorization') ? StandardRefusals::noCredential() : Caller::nobody();
        }

        return $this->callers[$token] ?? StandardRefusals::noCredential();
    }
}
