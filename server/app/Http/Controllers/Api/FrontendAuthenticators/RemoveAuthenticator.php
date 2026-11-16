<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\FrontendAuthenticators\AuthenticatorInPath;

/**
 * Remove an authenticator app (docs/design.md SEC-2, SEC-59, NTF-9): a person removes one of their own on
 * a first-party frontend, with a reauthentication each time. The removal is told to the person through the security notices,
 * by the hook the second factor part announces. Where it was their last factor their recovery codes go
 * with it, and a person who holds a role has their role's powers off until they set another up.
 */
final readonly class RemoveAuthenticator
{
    /**
     * @param  SecondFactorService  $factors  Removes it.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * Remove it.
     *
     * @param  Person  $personId  The person the path named: the caller.
     * @param  AuthenticatorInPath  $authenticatorId  One of the person's apps, as the path named it.
     */
    public function __invoke(Person $personId, AuthenticatorInPath $authenticatorId): null
    {
        $this->factors->removeAuthenticator($authenticatorId->authenticator);

        return null;
    }
}
