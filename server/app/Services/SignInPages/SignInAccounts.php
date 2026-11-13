<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\Suspensions;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\SignIn\FreshProof;
use App\Models\SignIn\SignInSession;

/**
 * Who a sign-in address names (docs/design.md MEM-20, SEC-16): the one person who signs in with it,
 * compared ignoring case as the people part's sign-in address rule compares it, while they may sign in.
 * A person merged into another, or suspended, signs in with nothing, and the pages answer them exactly
 * as an address nobody has.
 */
final readonly class SignInAccounts
{
    /**
     * @param  Suspensions  $suspensions  Whether a person is suspended.
     */
    public function __construct(private Suspensions $suspensions) {}

    /**
     * The person who signs in with an address and may sign in now; null otherwise.
     *
     * @param  string  $address  The address typed.
     */
    public function byAddress(string $address): ?Person
    {
        $point = ContactPoint::query()->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$address])->first();
        if ($point === null) {
            return null;
        }

        return $this->mayUse(Person::query()->whereKey($point->person_id)->first());
    }

    /**
     * A person by row key, while they may sign in; null otherwise.
     *
     * @param  int  $personKey  The person's row key, as a link or a session keeps it.
     */
    public function byKey(int $personKey): ?Person
    {
        return $this->mayUse(Person::query()->whereKey($personKey)->first());
    }

    /**
     * The person whose sign-in session asked for a fresh proof, while they may sign in; null otherwise.
     *
     * @param  FreshProof  $proof  The proof.
     */
    public function ofProof(FreshProof $proof): ?Person
    {
        $session = SignInSession::query()->whereKey($proof->sign_in_session_id)->first();

        return $session === null ? null : $this->byKey($session->personKey());
    }

    /**
     * The person, when they may sign in.
     *
     * @param  ?Person  $person  The person found, if any.
     */
    private function mayUse(?Person $person): ?Person
    {
        return $person === null || $person->isMerged() || $this->suspensions->isSuspended($person) ? null : $person;
    }
}
