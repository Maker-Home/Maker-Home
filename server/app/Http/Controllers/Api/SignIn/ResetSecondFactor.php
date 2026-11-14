<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Models\People\Person;
use App\Services\People\CallingPerson;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Reset a person's lost second factor (docs/design.md SEC-61, SEC-21, NTF-9, AUD-3, D118). It takes effect
 * at once: every authenticator app, passkey, security key and recovery code of the person is removed, and
 * every browser's sign-in session of theirs ends, so they sign in and set up a new one. The change is
 * recorded, and the hook it announces tells the person on every channel they have and every system admin.
 * A person never resets their own.
 *
 * The permission, the fresh proof asked each time and the transaction are the API layer's.
 */
final readonly class ResetSecondFactor
{
    /**
     * @param  SecondFactorService  $factors  Resets the factor.
     * @param  CallingPerson  $callers  Who is resetting it.
     */
    public function __construct(
        private SecondFactorService $factors,
        private CallingPerson $callers,
    ) {}

    /**
     * Reset it.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Person  $personId  The person the path named.
     * @return ?Refusal A refusal with code `ownSecondFactor` when the caller names themselves, or
     *                  `noSecondFactor` when the person has none to reset.
     */
    public function __invoke(Request $request, Person $personId): ?Refusal
    {
        $reset = $this->factors->reset($personId, $this->callers->of($request));

        return $reset instanceof Refusal ? $reset : null;
    }
}
