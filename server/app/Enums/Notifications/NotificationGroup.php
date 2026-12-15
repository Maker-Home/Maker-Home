<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * The group a notification to people is listed under where a person chooses how they are told (docs/design.md
 * NTF-1, NTF-3, POR-9): a fact of the notification, declared by the part that owns it, so a screen groups by
 * what the server says and never by a key's first word. A notice to a role is in the group of a role's
 * notices whatever its part says; a post to a destination is in none, since nobody chooses for it.
 */
enum NotificationGroup: string
{
    /** Registrations, waitlists, session passes, signatures asked for a session, reviews and no-shows, messages with instructors, teaching, and certifications. */
    case ClassesAndEvents = 'classesAndEvents';

    /** Payments, cards, invoices and refunds, the membership and household, agreements, items rented, and messages from the staff. */
    case BillingAndAccount = 'billingAndAccount';

    /** Sign-in links and codes asked for, a new device, a changed password, sign-in address or second factor, roles given or ended, and access cards. */
    case Security = 'security';

    /** The notices to the holders of a role, which a person is given only while they hold one of its roles. */
    case Roles = 'roles';
}
