<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendAuthenticators;

use App\Contracts\SignIn\SecondFactorStep;
use App\Http\Resources\FrontendAuthenticators\AuthenticatorApp;
use App\Http\Resources\FrontendAuthenticators\ListedPasskey;
use App\Http\Resources\FrontendAuthenticators\OwnSecondFactors;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\SecondFactorService;

/**
 * Read a person's own second factors on a first-party frontend (docs/design.md SEC-2, SEC-21, R274,
 * API-13): their authenticator apps and their passkeys and security keys, each by id and name, each
 * passkey with the address it belongs to and whether it works at the frontend's address; how many
 * recovery codes they have left unused; and whether they are to set a factor up now, because they hold a
 * role and have none. No secret and no code is answered.
 */
final readonly class ReadSecondFactors
{
    /**
     * @param  SecondFactorService  $factors  The person's second factors.
     * @param  SecondFactorStep  $step  Whether the person is to set one up now.
     */
    public function __construct(
        private SecondFactorService $factors,
        private SecondFactorStep $step,
    ) {}

    /**
     * Read them.
     *
     * @param  Person  $personId  The person the path named: the caller.
     */
    public function __invoke(Person $personId): OwnSecondFactors
    {
        $setUp = $this->factors->isSetUp($personId);

        return new OwnSecondFactors(
            array_map(static fn (Authenticator $authenticator): AuthenticatorApp => AuthenticatorApp::of($authenticator, $personId), $this->factors->authenticatorsOf($personId)),
            array_map(fn (Passkey $passkey): ListedPasskey => ListedPasskey::of($passkey, $this->factors->worksHere($passkey), $personId), $this->factors->passkeysOf($personId)),
            $setUp ? $this->factors->unusedRecoveryCodes($personId) : 0,
            $this->step->getSetUpStep($personId) !== null,
            $personId->publicId(),
        );
    }
}
