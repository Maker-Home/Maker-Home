<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * How a signature request reaches the person who signs (docs/design.md AGR-6).
 */
enum SignatureRequestDelivery: string
{
    /** A code on the instructor's card, which the person scans with their own phone. */
    case Code = 'code';

    /** A link to sign, sent to an email address. */
    case Email = 'email';
}
