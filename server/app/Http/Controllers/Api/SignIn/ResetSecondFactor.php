<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Reset a person's lost second factor (SEC-61, SEC-21, NTF-9, AUD-3). It takes effect
 * at once: every authenticator app, passkey, security key and recovery code of the person is removed, and
 * every browser's sign-in session of theirs ends, so they sign in and set up a new one. The change is
 * recorded, and the hook it announces tells the person on every channel they have and every system admin.
 * A person never resets their own. An integration key given the permission resets another's, and never
 * its maker's, since a key acts within its maker's authority; nothing it records names who reset it.
 */
final readonly class ResetSecondFactor
{
    /**
     * @param  SecondFactorService  $factors  Resets the factor.
     * @param  ActedByCaller  $actors  Who is resetting it: the caller's person, or an integration key.
     */
    public function __construct(
        private SecondFactorService $factors,
        private ActedByCaller $actors,
    ) {}

    /**
     * Reset it.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Person  $personId  The person the path named.
     * @return ?Refusal A refusal with code `noCredential` for a caller who is neither a person nor a key,
     *                  `ownSecondFactor` when the caller names themselves, or a key its maker, or
     *                  `noSecondFactor` when the person has none to reset.
     */
    public function __invoke(Request $request, Person $personId): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $reset = $this->factors->reset($personId, $by);

        return $reset instanceof Refusal ? $reset : null;
    }
}
