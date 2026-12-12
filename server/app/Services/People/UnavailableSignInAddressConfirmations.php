<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\SignInAddressConfirmations;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Support\Refusal;

/**
 * Asking a new sign-in address to confirm a change, until the sign-in pages bind their own: refused as
 * unavailable, since there is no page yet to confirm it on, so the operation changes nothing and keeps no
 * ID check.
 */
final readonly class UnavailableSignInAddressConfirmations implements SignInAddressConfirmations
{
    /**
     * Refused.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check.
     */
    #[\Override]
    public function requestConfirmation(Person $person, string $address, SignInAddressCheck $check): Refusal
    {
        return new Refusal(
            RefusalCode::Unavailable,
            'A new sign-in address cannot be confirmed yet. Try again later.',
            'The sign-in pages that confirm a new address are not installed on this server.',
        );
    }
}
