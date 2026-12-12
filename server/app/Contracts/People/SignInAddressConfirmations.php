<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Support\Refusal;

/**
 * Asking a new sign-in address to confirm a change an admin made for a person (docs/design.md MEM-21,
 * D119, SEC-16): a message goes to the new address, and the change is made through
 * {@see SignInAddressRepository::changeAddressForAnother()} with the ID check only once it is confirmed from there, on
 * the sign-in pages. An address another person signs in with is asked the same way as any other and its
 * confirmation changes nothing, so the answer never tells who else is on file. The sign-in pages own the
 * message and the confirmation and bind this; until they do, nothing can be asked.
 */
interface SignInAddressConfirmations
{
    /**
     * Ask the new address to confirm the change, inside the caller's transaction, so the request is kept
     * exactly when the ID check is.
     *
     * @param  Person  $person  The person whose sign-in address is to change.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check made for this change.
     * @return true|Refusal A refusal with code `unavailable` when the message cannot be sent now.
     */
    public function requestConfirmation(Person $person, string $address, SignInAddressCheck $check): true|Refusal;
}
