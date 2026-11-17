<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Registrations\RegistrationAddressConfirmation;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationAddressConfirmations;

/**
 * Prove the address a registration's confirmation went to (docs/design.md EVT-4, D214, SEC-32): the page
 * the button in that email opens calls it when the button there is pressed, with the token of that one
 * link, which reaches nothing else. Opening the link changes nothing; this press is the act. For every
 * registration of the same purchase it marks the address proven, and writes nothing typed into any record
 * but the one the purchase made. Where nobody is on file with the address, it becomes the sign-in address
 * of that record (`created`), so they sign in later with a link sent there. Where one record is on file,
 * the registrations are now that record's (`linked`), and the two records stand for an admin to join.
 * Where more than one is, or the buyer's address is no longer the one the purchase was made with, nothing
 * moves (`notLinked`), and in the last case nothing is marked. It signs nobody in, and a second press
 * answers what the first did and does nothing. For a registration an admin made, whose notice carries
 * the same button, it marks that registration's address proven and moves nothing (`notLinked`).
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
    public function __invoke(Registration $eventRegistrationId): RegistrationAddressConfirmation
    {
        return RegistrationAddressConfirmation::of($this->confirmations->press($eventRegistrationId));
    }
}
