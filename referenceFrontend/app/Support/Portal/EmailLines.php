<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Person;

/**
 * Which email lines a person's record draws, and their words (docs/design.md POR-9, MEM-21, SEC-14). A
 * person who signs in has one line, Email: the address they sign in with (`signInAddress`), which is also
 * where their messages go. Where they set a separate address for messages, `email` answers it, and it is
 * drawn on a second line, Email for messages, marked Not confirmed until the link sent to it is opened,
 * since their messages go to the address they sign in with until then. A person with no sign-in, or one
 * whose sign-in this caller is not given, has the one line Email, from `email`.
 *
 * Kept apart from the pages that draw it, so the admin's page of a person can draw the same lines with the
 * same words.
 */
final class EmailLines
{
    /** The first line's name. */
    public const string EMAIL = 'Email';

    /** The second line's name, and its form's field. */
    public const string FOR_MESSAGES = 'Email for messages';

    /** The mark of a separate address whose link was not opened yet. */
    public const string NOT_CONFIRMED = 'Not confirmed';

    /** Why the controls of a separate address are drawn disabled while the import source is in charge (MIG-25). */
    public const string KEPT_ELSEWHERE = 'Kept in the old member system';

    /**
     * The address of the line Email: the one they sign in with, or, where there is none or it is not given,
     * the one set for their messages.
     *
     * @param  Person  $person  The record as it was read.
     * @return ?string Null where there is none.
     */
    public static function email(Person $person): ?string
    {
        return $person->signInAddress ?? $person->email;
    }

    /**
     * The separate address for messages, of a person who signs in and set one other than their sign-in
     * address.
     *
     * @param  Person  $person  The record as it was read.
     * @return ?string Null where there is none, or the person has no sign-in this caller is given.
     */
    public static function forMessages(Person $person): ?string
    {
        $signIn = $person->signInAddress;
        $email = $person->email;
        if ($signIn === null || $email === null || mb_strtolower($signIn) === mb_strtolower($email)) {
            return null;
        }

        return $email;
    }

    /**
     * Whether the separate address still waits for its link to be opened.
     *
     * @param  Person  $person  The record as it was read.
     */
    public static function waits(Person $person): bool
    {
        return self::forMessages($person) !== null && $person->emailConfirmed !== true;
    }

    /**
     * What the line of a separate address not confirmed says after its mark: where the messages go meanwhile.
     *
     * @param  string  $signIn  The address they sign in with.
     * @param  string  $forMessages  The separate address.
     */
    public static function waiting(string $signIn, string $forMessages): string
    {
        return 'We send your messages to '.$signIn.' until you open the link we sent to '.$forMessages.'.';
    }
}
