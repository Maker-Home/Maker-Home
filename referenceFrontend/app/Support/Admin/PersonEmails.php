<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Person;

/**
 * A person's email addresses as an admin's screens draw them (ADM-2, MEM-21): a person who signs in has
 * one email, the address they sign in with, and may have a separate address for messages beside it. A
 * caller the read did not give the person's sign-in fields (`secondFactorSetUp` absent) is shown the
 * address the read gave, `email`, as one line, so the sign-in address is never drawn to one not given it.
 */
final readonly class PersonEmails
{
    /**
     * Whether the read gave the caller the person's sign-in address and they have one, so their Email is
     * the address they sign in with.
     *
     * @param  Person  $person  The person as the API answered them to the caller.
     */
    public static function signsIn(Person $person): bool
    {
        return $person->secondFactorSetUp !== null && $person->signInAddress !== null;
    }

    /**
     * The separate address for messages of a person who signs in: the address they set, where it is not
     * their sign-in address in any case of letters, confirmed or not. Null where they have none, and for a
     * person who does not sign in or whose sign-in address the read did not give.
     *
     * @param  Person  $person  The person as the API answered them to the caller.
     */
    public static function separate(Person $person): ?string
    {
        if (! self::signsIn($person) || $person->email === null) {
            return null;
        }

        return mb_strtolower($person->email) === mb_strtolower((string) $person->signInAddress) ? null : $person->email;
    }
}
