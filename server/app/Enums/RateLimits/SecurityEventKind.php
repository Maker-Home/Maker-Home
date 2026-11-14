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

    /** A wrong password typed on a sign-in page, counted by the caller's address (SEC-28, AUD-3). */
    case WrongPassword = 'wrongPassword';

    /** An integration key calling from an address it has not called from before (SEC-28). */
    case KeyNewAddress = 'keyNewAddress';

    /** A caller the permission function refused an operation (SEC-28), counted against the caller. */
    case PermissionRefused = 'permissionRefused';

    /** An integration key whose calls on a day were far above its own recent days (SEC-28, PRM-12). */
    case KeyUnusualVolume = 'keyUnusualVolume';
}
