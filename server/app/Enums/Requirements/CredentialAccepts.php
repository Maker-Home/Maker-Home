<?php

declare(strict_types=1);

namespace App\Enums\Requirements;

/**
 * Which credential meets a certification's requirement of a credential (docs/design.md CERT-15).
 */
enum CredentialAccepts: string
{
    /** An access card assigned to the person. */
    case AccessCard = 'accessCard';

    /** A badge the person enrolled on a phone, not revoked, that has been scanned and accepted at least once. */
    case Badge = 'badge';

    /** Either of the two. */
    case Either = 'either';
}
