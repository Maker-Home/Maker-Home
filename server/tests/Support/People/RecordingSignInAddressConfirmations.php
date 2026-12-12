<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\SignInAddressConfirmations;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;

/**
 * Asking a new sign-in address to confirm, for a test: each ask is kept in order, and nothing is sent.
 * A test that confirms one makes the change itself, as the sign-in pages would once the link is used.
 */
final class RecordingSignInAddressConfirmations implements SignInAddressConfirmations
{
    /** @var list<array{person: Person, address: string, check: SignInAddressCheck}> Each ask, oldest first. */
    public array $asked = [];

    /**
     * Keep the ask.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check.
     */
    #[\Override]
    public function requestConfirmation(Person $person, string $address, SignInAddressCheck $check): true
    {
        $this->asked[] = ['person' => $person, 'address' => $address, 'check' => $check];

        return true;
    }
}
