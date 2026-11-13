<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use Illuminate\Http\Request;

/**
 * The limit on refused credentials until the rate limits part binds its own: nothing is counted, so the
 * credential's own refusal is always the answer.
 */
final readonly class NoRefusedCredentialLimit implements RefusedCredentialLimit
{
    /**
     * Count nothing.
     *
     * @param  Request  $request  The request whose credential was refused.
     */
    #[\Override]
    public function refusedCredential(Request $request): ?RefusalResponse
    {
        return null;
    }
}
