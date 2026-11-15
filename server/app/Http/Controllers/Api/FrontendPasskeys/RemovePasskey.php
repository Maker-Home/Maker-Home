<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendPasskeys;

use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\SecondFactorService;

/**
 * Remove a passkey or security key (docs/design.md SEC-2, SEC-59, R274): a person removes one of their
 * own through a first-party frontend, of this frontend's address or of any other, so one that works only elsewhere can
 * be removed here. It is told to the person through the security notices. When it was their last second
 * factor, their recovery codes go with it, and a role's powers are off until another is set up.
 */
final readonly class RemovePasskey
{
    /**
     * @param  SecondFactorService  $factors  Removes it.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * Remove it.
     *
     * @param  Person  $personId  The person the path named, whom the caller reaches: the caller.
     * @param  Passkey  $passkeyId  One of that person's passkeys.
     */
    public function __invoke(Person $personId, Passkey $passkeyId): null
    {
        $this->factors->removePasskey($passkeyId);

        return null;
    }
}
