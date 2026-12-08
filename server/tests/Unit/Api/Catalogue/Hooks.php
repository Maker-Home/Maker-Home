<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The area each hook is announced in (docs/design.md section 6.3), written by hand. A hook added to the
 * catalogue adds its row here.
 */
final class Hooks
{
    /** @var array<string, string> */
    public const array ROWS = [
        'person.created' => 'people',
        'person.updated' => 'people',
        'person.merged' => 'people',
        'membership.started' => 'membership',
        'membership.renewed' => 'membership',
        'membership.firstTermStarted' => 'membership',
        'membership.planChanged' => 'membership',
        'membership.graceStarted' => 'membership',
        'membership.lapsed' => 'membership',
        'membership.canceled' => 'membership',
        'membership.ended' => 'membership',
        'membership.suspended' => 'membership',
        'membership.reinstated' => 'membership',
        'integration.quiet' => 'integrations',
        'integration.heard' => 'integrations',
        'plugin.changed' => 'integrations',
        'message.bounced' => 'messages',
        'message.complained' => 'messages',
        'signIn.newDevice' => 'signInAndSecurity',
        'password.changed' => 'signInAndSecurity',
        'signInAddress.changed' => 'signInAndSecurity',
        'secondFactor.setUp' => 'signInAndSecurity',
        'secondFactor.removed' => 'signInAndSecurity',
        'secondFactor.reset' => 'signInAndSecurity',
        'role.granted' => 'signInAndSecurity',
        'role.ended' => 'signInAndSecurity',
        'role.neededCertificationStopped' => 'signInAndSecurity',
        'integrationKey.created' => 'signInAndSecurity',
        'integrationKey.revoked' => 'signInAndSecurity',
        'integrationKey.replaced' => 'signInAndSecurity',
        'badgeEnrollment.created' => 'signInAndSecurity',
        'accessCard.assigned' => 'signInAndSecurity',
        'accessCard.unassigned' => 'signInAndSecurity',
        'personalToken.revoked' => 'signInAndSecurity',
        'webhookSubscription.changed' => 'integrations',
        'agreement.signed' => 'people',
        'agreement.versionPublished' => 'people',
        'agreement.signAgainDue' => 'people',
        'agreement.signatureExpiring' => 'people',
        'recurringItem.started' => 'store',
        'recurringItem.renewed' => 'store',
        'recurringItem.expiring' => 'store',
        'recurringItem.expired' => 'store',
        'recurringItem.ended' => 'store',
        'item.waitlistOffered' => 'store',
        'payment.succeeded' => 'payments',
        'payment.failed' => 'payments',
        'payment.refunded' => 'payments',
        'payment.disputed' => 'payments',
        'paymentMethod.expiring' => 'payments',
        'recoveryCase.opened' => 'payments',
        'recoveryCase.needsContact' => 'payments',
        'recoveryCase.closed' => 'payments',
        'mailingList.subscribed' => 'messages',
        'mailingList.unsubscribed' => 'messages',
        // The events part.
        'event.published' => 'events',
        'event.changed' => 'events',
        'event.canceled' => 'events',
        'event.attendanceDue' => 'events',
        'event.attendanceSubmitted' => 'events',
        // The registrations part.
        'registration.confirmed' => 'events',
        'registration.canceled' => 'events',
        'registration.checkedIn' => 'events',
        'registration.completed' => 'events',
        'registration.waitlistOffered' => 'events',
        'classRequest.created' => 'events',
        'classRequest.scheduled' => 'events',
        'classRequest.closed' => 'events',
        'course.teacherNeeded' => 'events',
        'event.teacherNeeded' => 'events',
        'teachingOffer.created' => 'events',
        'teachingOffer.accepted' => 'events',
        'teachingOffer.declined' => 'events',
        'teachingOffer.withdrawn' => 'events',
        'instructorApplication.created' => 'events',
        'instructorApplication.accepted' => 'events',
        'instructorApplication.declined' => 'events',
        'instructorApplication.withdrawn' => 'events',
        // The closures part.
        'closure.declared' => 'events',
        'closure.lifted' => 'events',
        // The no-shows part.
        'noShow.recorded' => 'events',
        'noShow.appealed' => 'events',
        'registrationBlock.approved' => 'events',
        'registrationBlock.ended' => 'events',
        // The reports part.
        'report.exported' => 'signInAndSecurity',
        'reportSchedule.created' => 'signInAndSecurity',
        // The certifications part.
        'certification.granted' => 'certifications',
        'certification.revoked' => 'certifications',
        'certification.expiring' => 'certifications',
        'certification.expired' => 'certifications',
        'certification.permissionsChanged' => 'certifications',
        // The access part.
        'session.started' => 'access',
        'session.ended' => 'access',
        'hardware.changed' => 'access',
    ];
}
