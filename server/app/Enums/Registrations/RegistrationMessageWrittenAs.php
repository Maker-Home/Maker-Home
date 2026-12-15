<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * What the writer of a message about a registration was to it when they wrote (docs/design.md EVT-46), kept
 * as a fact. The first three, and the person's own link, are the student's side; an instructor of the session
 * is the other; an admin who manages events writes to both.
 */
enum RegistrationMessageWrittenAs: string
{
    /** The person registered, signed in or by the link that manages the registration. */
    case Student = 'student';

    /** A guardian of the person registered. */
    case Guardian = 'guardian';

    /** The person who registered and paid for them. */
    case Registrar = 'registrar';

    /** An instructor named on the session. */
    case Instructor = 'instructor';

    /** An admin who manages events, or an integration key given the permission. */
    case Admin = 'admin';

    /**
     * Whether it is the student's side: the person, a guardian or whoever registered them.
     */
    public function isStudentSide(): bool
    {
        return $this === self::Student || $this === self::Guardian || $this === self::Registrar;
    }
}
