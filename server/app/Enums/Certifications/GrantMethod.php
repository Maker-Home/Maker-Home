<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

/**
 * How a grant of a certification was made (docs/design.md CERT-3, CERT-4, CERT-12, CERT-13).
 */
enum GrantMethod: string
{
    /** By completing a session of the program that grants it. */
    case SessionCompleted = 'session';

    /** By hand, by a person allowed to grant it, after a one-to-one check, with a note. */
    case Hand = 'hand';

    /** Brought in from the system the records came from. */
    case Import = 'import';
}
