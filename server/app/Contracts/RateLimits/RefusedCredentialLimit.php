<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Support\Api\RefusalResponse;
use Illuminate\Http\Request;

/**
 * The limit on refused credentials (docs/design.md SEC-7, SEC-28): a credential that was sent and is
 * unknown, ended or run out is counted against the caller's address, so that guessing tokens or keys is
 * limited as a call with no credential is.
 *
 * The step that identifies the caller asks it once for each credential it refuses, before it answers the
 * refusal. The rate limits part binds it; until that part is there, nothing is counted.
 */
interface RefusedCredentialLimit
{
    /**
     * Count one refused credential against the caller's address.
     *
     * @param  Request  $request  A request whose connection the API layer has read, and whose credential
     *                            was refused.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, once the address is over its
     *                          limit; null when the credential's own refusal is the answer.
     */
    public function refusedCredential(Request $request): ?RefusalResponse;
}
