<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationAddressConfirmations;

/**
 * Prove the address a registration's confirmation went to (docs/design.md EVT-4, D214, SEC-32): the page
 * the button in that email opens calls it when the button there is pressed, with the token of that one
 * link, which reaches nothing else. Opening the link changes nothing; this press is the act. For every
 * registration of the same purchase it marks the address proven and confirms the email on the buyer's
 * record. Where no record signs in with that address it becomes the buyer's sign-in address, so they sign
 * in later with a link sent there and no password. Where one record signs in with it, the buyer's record
 * is merged into that one, keeping the record on file and its sign-in; where that merge is refused, both
 * stand for an admin to join. It signs nobody in, and a second press changes nothing.
 */
final readonly class ConfirmRegistrationAddress
{
    /**
     * @param  RegistrationAddressConfirmations  $confirmations  The press.
     */
    public function __construct(private RegistrationAddressConfirmations $confirmations) {}

    /**
     * Press it.
     *
     * @param  Registration  $eventRegistrationId  The registration the path names, which the link was issued for.
     */
    public function __invoke(Registration $eventRegistrationId): null
    {
        $this->confirmations->press($eventRegistrationId);

        return null;
    }
}
