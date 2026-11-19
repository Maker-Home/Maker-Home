<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * Who gives a signature of an agreement for a person (docs/design.md AGR-2, AGR-8). A person under 18 is
 * current only once both have signed; an adult signs alone.
 */
enum AgreementSigner: string
{
    /** The person signs for themselves. */
    case Person = 'person';

    /** A parent or guardian signs for a person under 18: one on record, or one not on record who signed at the door. */
    case Guardian = 'guardian';
}
