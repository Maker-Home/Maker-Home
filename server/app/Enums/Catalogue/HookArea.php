<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * What a hook is about, as `x-catalogues.hooks` groups the hooks.
 */
enum HookArea: string
{
    case People = 'people';
    case Membership = 'membership';
    case Integrations = 'integrations';
    case Messages = 'messages';
    case SignInAndSecurity = 'signInAndSecurity';

    // The services part.

    /** An extra service a member holds: started, renewed, expiring, expired, ended (SVC-6). */
    case Store = 'store';

    // The payments part.

    /** Money taken, refunded or disputed, a saved method running out, the cases of failed payments (PAY-21), and instructors' reimbursement requests (INS-9). */
    case Payments = 'payments';

    // The events part.

    /** An event on the calendar: published, changed or canceled, and a registration for one confirmed or canceled (section 6.3, EVT-3, EVT-8). */
    case Events = 'events';

    // The certifications part.

    /** A certification a person holds: granted or revoked (section 6.3, CERT-4, CERT-9). */
    case Certifications = 'certifications';

    // The access part.

    /** A tool or an area: a session at a tool started or ended (section 6.3, ACC-9). */
    case Access = 'access';
}
