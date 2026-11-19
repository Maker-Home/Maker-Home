<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Who signs through a signature request (docs/design.md AGR-6, AGR-8).
 */
enum SignatureRequestSigner: string
{
    /** The person signs for themselves. */
    case Person = 'person';

    /** A parent or guardian signs for a person under 18. */
    case Guardian = 'guardian';
}
