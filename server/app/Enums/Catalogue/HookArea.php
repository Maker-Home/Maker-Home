<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * What a hook is about, as `x-catalogues.hooks` groups the hooks.
 */
enum HookArea: string
{
    /** A person's record, their agreements and their violations. */
    case People = 'people';

    /** A membership: begun, renewed, changed, in grace, lapsed, canceled, ended, suspended or reinstated. */
    case Membership = 'membership';

    /** An integration key's health, a plugin or an outgoing webhook subscription. */
    case Integrations = 'integrations';

    /** A message that bounced or was marked unwanted, and a mailing list's subscriptions. */
    case Messages = 'messages';

    /** Signing in, passwords, second factors, roles, keys, tokens, badges, cards, and what leaves the system. */
    case SignInAndSecurity = 'signInAndSecurity';

    /** An extra service a member holds: started, renewed, expiring, expired, ended (SVC-6). */
    case Store = 'store';

    /** Money taken, refunded or disputed, a saved method running out, the cases of failed payments (PAY-21), and reimbursement requests (PAY-74). */
    case Payments = 'payments';

    /** A session on the calendar: published, changed or canceled, and a registration for one confirmed or canceled (INT-7, EVT-3, EVT-8). */
    case Events = 'events';

    /** A certification a person holds: granted or revoked (INT-7, CERT-4, CERT-9). */
    case Certifications = 'certifications';

    /** A tool or an area: a session at a tool started or ended (INT-7, ACC-9). */
    case Access = 'access';
}
