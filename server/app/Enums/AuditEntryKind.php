<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an audit entry is about, as the contract's audit entry names it.
 */
enum AuditEntryKind: string
{
    /** A record changed (AUD-1). */
    case Change = 'change';

    /** A sensitive reading (AUD-2). */
    case SensitiveRead = 'sensitiveRead';

    /** A sign-in that succeeded or failed (AUD-3). */
    case SignIn = 'signIn';

    /** A fresh proof, a second factor, a role, a key or a token (AUD-3). */
    case Security = 'security';
}
