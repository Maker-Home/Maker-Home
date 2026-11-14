<?php

declare(strict_types=1);

namespace App\Enums\RateLimits;

/**
 * The refusals and the unusual uses the security events count (docs/design.md SEC-28): each a row of
 * `security_events`.
 */
enum SecurityEventKind: string
{
    /** A caller over a rate limit (SEC-7); the row's window is the wait the limiter gave. */
    case OverLimit = 'overLimit';

    /** A credential that was sent and is unknown, ended or run out. */
    case BadCredential = 'badCredential';

    /** A request from a blocked address (SEC-7). */
    case AddressBlocked = 'addressBlocked';

    /** An integration key calling from an address it has not called from before (SEC-28). */
    case KeyNewAddress = 'keyNewAddress';

    /** A caller the permission function refused an operation (SEC-28), counted against the caller. */
    case PermissionRefused = 'permissionRefused';
}
