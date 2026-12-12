<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\FrontendSecurity;

use App\Contracts\People\SignInAddressRepository;
use App\Http\Resources\FrontendSecurity\SignInSecurity;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAddressUndos;

/**
 * Read how the person signs in (docs/design.md SEC-20, MEM-21, R99, R241): their sign-in address, whether
 * they have a password, the least and the suggested length of a new one, and until when a further change
 * of their own sign-in address waits for the undo of their last one, as the server's own security page
 * shows them. Only the person themselves reads it, from the browser signed in to the session their token
 * names; any other person's id is answered as not found by the layer.
 */
final readonly class ReadSignInSecurity
{
    /**
     * @param  SignInAddressRepository  $signInAddresses  The person's sign-in address.
     * @param  Passwords  $passwords  Whether they have a password, and its lengths.
     * @param  SignInAddressUndos  $undos  Until when their own change of address waits.
     */
    public function __construct(
        private SignInAddressRepository $signInAddresses,
        private Passwords $passwords,
        private SignInAddressUndos $undos,
    ) {}

    /**
     * Read it.
     *
     * @param  Person  $personId  The person the path named, whom the caller reaches: the person signed in,
     *                            since only the relationship `own` gives the permission and the first-party
     *                            step holds the browser to the session the token names.
     */
    public function __invoke(Person $personId): SignInSecurity
    {
        return new SignInSecurity(
            $this->signInAddresses->findForPerson($personId)?->value,
            $this->passwords->has($personId),
            $this->passwords->minPasswordLength($personId),
            $this->passwords->suggestedPasswordLength($personId),
            $this->undos->ownChangeHeldUntil($personId),
            $personId->publicId(),
        );
    }
}
