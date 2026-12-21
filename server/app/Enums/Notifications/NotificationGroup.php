<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * The group a notification to people is listed under where a person chooses how they are told (docs/design.md
 * NTF-1, NTF-3, POR-9): a fact of the notification, declared by the part that owns it, so a screen groups by
 * what the server says and never by a key's first word. Each group says what its notices are about: a notice
 * to a role is in the group its part declares, as a notice to a person is, and a post to a destination is in
 * none, since nobody chooses for it.
 */
enum NotificationGroup: string
{
    /** Registrations, waitlists, session passes, signatures asked for a session, reviews and no-shows, messages with instructors, teaching, and certifications; and to the holders of a role, sessions scheduled, asked for or changed by an instructor, sessions that need a teacher, offers to teach, instructor applications and certifications to sign off. */
    case ClassesAndEvents = 'classesAndEvents';

    /** Payments, cards, invoices and refunds, the membership and household, agreements, items rented, and messages from an admin; and to the holders of a role, people joining, recurring items, reimbursement requests and directory syncs. */
    case BillingAndAccount = 'billingAndAccount';

    /** Sign-in links and codes asked for, a new device, a changed password, sign-in address or second factor, roles given or ended, and access cards; and to the holders of a role, second factors, roles given or ended, and summaries of integration keys. */
    case Security = 'security';
}
