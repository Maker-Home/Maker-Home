<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\CallerIdentifier;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Tests\Support\Api\ScriptedCallerIdentifier;

/**
 * Who calls, for the table of holders: a caller the table named by a token of its own, and any other
 * token as the application identifies it, so an asker that reads the caller's own token row (the current
 * token's read and revocation) is called with a real token.
 */
final readonly class HolderCallerIdentifier implements CallerIdentifier
{
    /**
     * @param  ScriptedCallerIdentifier  $scripted  The callers the table named.
     * @param  CallerIdentifier  $real  The application's own identifier.
     */
    public function __construct(
        private ScriptedCallerIdentifier $scripted,
        private CallerIdentifier $real,
    ) {}

    /**
     * The caller the table named by the request's token, or the one the application finds for it.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        $named = $this->scripted->identify($request);

        return $named instanceof Refusal && $request->bearerToken() !== null ? $this->real->identify($request) : $named;
    }
}
