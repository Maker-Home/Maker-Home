<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Contracts\CallerIdentifier;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Tests\Support\Api\ScriptedCallerIdentifier;

/**
 * A caller identifier that answers as the scripted one does, but for a request that sends a frontend's
 * key in `MH-Test-Frontend-Key` beside a token: the token is refused and the key is kept beside it as
 * good, as the real identifier keeps a frontend's key beside a token that has ended.
 */
final readonly class KeyBesideRefusedToken implements CallerIdentifier
{
    /** The header that names the good key. */
    public const string HEADER = 'MH-Test-Frontend-Key';

    /**
     * @param  ScriptedCallerIdentifier  $scripted  Answers every other request.
     */
    public function __construct(private ScriptedCallerIdentifier $scripted) {}

    /**
     * The caller, or the refusal of a token beside a good key.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        $key = PublicId::fromText((string) $request->headers->get(self::HEADER));
        if (! $key instanceof PublicId) {
            return $this->scripted->identify($request);
        }
        (new VerifiedIntegrationKey($key))->keepBesideRefusedToken($request);

        return StandardRefusals::noCredential();
    }
}
