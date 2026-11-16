<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;

/**
 * The reauthentication records until the sign-in part binds its own: no reauthentication has been given, so an operation
 * that asks for one is refused.
 */
final readonly class NoReauthentications implements ReauthenticationVerifier
{
    /**
     * None counts.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Reauthentication  $asked  What the operation asks for.
     * @param  string  $operationId  The operation.
     * @param  list<string>  $recordIds  The ids in the path.
     */
    #[\Override]
    public function hasReauthentication(Caller $caller, Reauthentication $asked, string $operationId, array $recordIds): bool
    {
        return false;
    }

    /**
     * Nothing to claim: no reauthentication was named.
     */
    #[\Override]
    public function claim(): bool
    {
        return true;
    }
}
