<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Http\Resources\FrontendAuthenticators\RecoveryCodeSet;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;

/**
 * Make new recovery codes (docs/design.md SEC-2, SEC-59): a person makes their own on a first-party
 * frontend, a new set, answered this once, in place of the set they had, which stops working. It asks a reauthentication each
 * time. Recovery codes come with a second factor, so a person with none is refused. This is also how a
 * person whose codes they never saw, the answer that carried them lost on its way, gets a set they can
 * keep.
 */
final readonly class MakeRecoveryCodes
{
    /**
     * @param  SecondFactorService  $factors  Makes the codes.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * Make them.
     *
     * @param  Person  $personId  The person the path named: the caller.
     * @return RecoveryCodeSet|Refusal A refusal with code `noSecondFactor` for a person with no second factor.
     */
    public function __invoke(Person $personId): RecoveryCodeSet|Refusal
    {
        $codes = $this->factors->ownRecoveryCodes($personId);

        return $codes instanceof Refusal ? $codes : new RecoveryCodeSet($codes);
    }
}
