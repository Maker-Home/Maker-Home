<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * The group a notification to people is listed under where a person chooses how they are told (NTF-1,
 * NTF-3, POR-9): a fact of the notification, declared by the part that owns it, so a screen groups by what
 * the server says and never by a key's first word.
 *
 * Each group says what its notices are about: a notice to a role is in the group its part declares, as a
 * notice to a person is, and a post to a destination is in none, since nobody chooses for it.
 */
enum NotificationGroup: string
{
    /** What the payer is told about money: cards, invoices, payments, disputes, refunds, donations, the recovery of a failed payment, a renewal coming, and reimbursement requests. */
    case Billing = 'billing';

    /** The membership and household, invitations, agreements and signatures, items rented and their waitlists, joining, referrals, violations, reports, the import's asks, directory syncs, and a message from an admin. */
    case MembershipAndAccount = 'membershipAndAccount';

    /** Registrations, waitlists, session passes, signatures asked for a session, reviews and no-shows, messages from an instructor, and certifications. */
    case ClassesAndEvents = 'classesAndEvents';

    /** Offers to teach, instructor applications, session requests and change requests, a teacher needed, a student's message, and to the holders of a role, sessions scheduled, moved or canceled. */
    case Teaching = 'teaching';

    /** Sign-in links and codes asked for, a new device, a changed password, sign-in address or second factor, roles given or ended, and access cards; and to the holders of a role, second factors, roles given or ended, and summaries of integration keys. */
    case Security = 'security';

    /**
     * Whether the group is fixed: each of its notices goes on every channel the person has and none can be
     * turned off, so the person chooses nothing for it (NTF-3, NTF-9).
     */
    public function isFixed(): bool
    {
        return $this === self::Billing;
    }
}
