<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\SignInAddressConfirmations;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Support\Refusal;

/**
 * The stand-in for asking a new sign-in address to confirm a change where the sign-in pages bind none:
 * refused as unavailable, since no page confirms it, so the operation changes nothing and keeps no ID
 * check.
 */
final readonly class UnavailableSignInAddressConfirmations implements SignInAddressConfirmations
{
    /**
     * Refused.
     *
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
