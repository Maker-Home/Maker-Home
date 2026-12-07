<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Services\Contract\PermissionCatalogue;

/**
 * The facts about the permissions that no operation's route can state (docs/design.md PRM-1, PRM-5, API-10),
 * written by hand and kept small: the mark of a key, its meaning and words where the default would mislead,
 * the group of a resource no route names, and the grid a screen draws, its second rows, extra ticks and
 * sentences. The generator of the permissions' catalogue reads them beside what the routes declare
 * ({@see PermissionCatalogue}), and fails a fact for a key no operation declares.
 *
 * A key is named by its string, never by a case of the catalogue, since these are read before the case
 * exists. Each constant is the default of the property beside it, so a test gives facts of its own.
 */
final readonly class PermissionFacts
{
    /**
     * The mark of a key, where it has one: the types of record a holding of it may be limited to (PRM-5).
     *
     * @var array<string, array{mayBeLimitedTo: list<string>}>
     */
    public const array MARKS = [
        'access.accessCard.create' => ['mayBeLimitedTo' => ['course']],
        'access.accessCard.view' => ['mayBeLimitedTo' => ['course']],
        'access.accessRecord.view' => ['mayBeLimitedTo' => ['area']],
        'access.area.create' => ['mayBeLimitedTo' => ['area']],
        'access.area.delete' => ['mayBeLimitedTo' => ['area']],
        'access.area.edit' => ['mayBeLimitedTo' => ['area']],
        'access.area.returnToService' => ['mayBeLimitedTo' => ['area']],
        'access.area.takeOutOfService' => ['mayBeLimitedTo' => ['area']],
        'access.area.view' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.create' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.delete' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.edit' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.installRelease' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.unlock' => ['mayBeLimitedTo' => ['area']],
        'access.hardware.view' => ['mayBeLimitedTo' => ['area']],
        'access.hardwareRelease.delete' => ['mayBeLimitedTo' => ['area']],
        'access.hardwareRelease.edit' => ['mayBeLimitedTo' => ['area']],
        'access.hardwareRelease.view' => ['mayBeLimitedTo' => ['area']],
        'access.tool.create' => ['mayBeLimitedTo' => ['area']],
        'access.tool.delete' => ['mayBeLimitedTo' => ['area']],
        'access.tool.edit' => ['mayBeLimitedTo' => ['area']],
        'access.tool.returnToService' => ['mayBeLimitedTo' => ['area']],
        'access.tool.takeOutOfService' => ['mayBeLimitedTo' => ['area']],
        'access.tool.view' => ['mayBeLimitedTo' => ['area']],
        'access.toolSession.view' => ['mayBeLimitedTo' => ['area']],
        'certifications.certification.create' => ['mayBeLimitedTo' => ['area']],
        'certifications.certification.delete' => ['mayBeLimitedTo' => ['area']],
        'certifications.certification.edit' => ['mayBeLimitedTo' => ['area']],
        'certifications.certification.view' => ['mayBeLimitedTo' => ['area', 'course']],
        'certifications.certificationDocument.create' => ['mayBeLimitedTo' => ['area']],
        'certifications.certificationHolding.create' => ['mayBeLimitedTo' => ['area', 'course']],
        'certifications.certificationHolding.revoke' => ['mayBeLimitedTo' => ['area', 'course']],
        'certifications.certificationHolding.view' => ['mayBeLimitedTo' => ['area', 'course']],
        'members.courseField.edit' => ['mayBeLimitedTo' => ['course']],
        'members.identityCheck.create' => ['mayBeLimitedTo' => ['course']],
        'members.identityCheck.view' => ['mayBeLimitedTo' => ['course']],
        'messages.announcement.create' => ['mayBeLimitedTo' => ['mailingList']],
        'messages.announcement.delete' => ['mayBeLimitedTo' => ['mailingList']],
        'messages.announcement.edit' => ['mayBeLimitedTo' => ['mailingList']],
        'messages.broadcast.cancelSend' => ['mayBeLimitedTo' => ['mailingList']],
        'messages.broadcast.send' => ['mayBeLimitedTo' => ['mailingList']],
    ];

    /**
     * What a key means, in one sentence, by the key: the catalogue's `meaning`.
     *
     * @var array<string, string>
     */
    public const array MEANINGS = [
        'access.accessCard.create' => 'Assign an access card to a person, and replace one in the same step.',
        'access.accessCard.delete' => 'Unassign any person\'s access card.',
        'access.accessCard.mine.delete' => 'Unassign one\'s own access card, when it is lost.',
        'access.accessCard.view' => 'List a person\'s access cards, the unassigned ones included, but never a card\'s number: a person their own, and a role for anyone.',
        'access.area.view' => 'See the areas that access is controlled to, with whether each is in service and the hardware located there.',
        'access.badgeEnrollment.delete' => 'Revoke a phone enrolled for any person\'s badge.',
        'access.badgeEnrollment.mine.delete' => 'Revoke a phone enrolled for one\'s own badge.',
        'access.badgeEnrollment.view' => 'List a person\'s phones enrolled for the badge, the revoked ones included, but never a key (POR-5).',
        'access.presence.view' => 'Read who is in the building: everyone with an allowed scan in the building within the setting, each by their short name. A wall display\'s key holds it while its screen is who\'s here.',
        'access.tool.view' => 'See the tools that access is controlled to, with whether each is in service, what each requires and what it would take the caller to use it, and the hardware located there. A member in good standing holds it.',
        'certifications.certification.view' => 'See the certifications as an admin defines them: each one\'s figures, the course that grants it and the one that refreshes it, and the area it is managed from. A holding limited to an area reaches the certifications managed from it and every area inside it; one limited to a course, those that course grants or refreshes.',
        'certifications.certificationHolding.create' => 'Grant a certification by hand, after a one-to-one check, with a note: a first grant, or a renewal where the certification may be renewed by a new grant. It asks a recent reauthentication.',
        'certifications.certificationHolding.revoke' => 'Revoke a person\'s certification at once, with a reason.',
        'certifications.certificationHolding.view' => 'See who holds a certification, where each holding stands and every grant of it. A person sees their own, and an adult of a household those of its people (D142).',
        'events.classRequest.view' => 'Read class requests: one\'s own, or every one for a role that sees events.',
        'events.classReview.view' => 'Read every class review with who wrote it, and the Class reviews and Review comments reports.',
        'events.classReviewSummary.view' => 'Read what the reviews of any course\'s classes say, naming nobody, as its instructors do.',
        'events.closure.view' => 'Read the closures the board declared, each with its period, its reason, its announcements and who declared and lifted it.',
        'events.course.view' => 'Read the courses, the reusable definitions of classes, with their defaults and age lines. A person signed in has it for each course they can come to.',
        'events.courseInstructor.edit' => 'Mark a person on a course\'s list of instructors active or not active for it. An instructor marks themselves for a course they teach, while their second factor is live.',
        'events.courseInstructor.view' => 'Read the list of a course\'s instructors, the people who hold the certification it names for its teachers. No relationship gives it: a person who reads a course as one who can come to it does not read who teaches it here.',
        'events.courseText.edit' => 'Change a course\'s description and its picture, and nothing else of it: not its name, its rules, its prices, its seats or its categories. A person on the course\'s list of instructors holds it for that course alone.',
        'events.demand.view' => 'Read the demand for a course: how many people want it, the days and times they asked for, its waiting lists and its last classes, in numbers and never a name. A person on the course\'s list of instructors reads the numbers of that course.',
        'events.event.message' => 'Send a message to the people registered for an event, by email: one broadcast to the computed list of its registrants. An instructor of the class holds it for that class alone.',
        'events.eventChangeRequest.view' => 'Read the requests to move or cancel a class: every one, for a role that runs events, and their own for an instructor of the class.',
        'events.eventRegistration.cancel' => 'Cancel any person\'s registration for an event.',
        'events.eventRegistration.changePricingLevel' => 'Change the option of any person\'s registration for an event, until its attendance is submitted. An instructor of the class holds it for the people on their roster.',
        'events.eventRegistration.clearNoShowExcuse' => 'Clear the excuse given for a no-show.',
        'events.eventRegistration.excuseNoShow' => 'Excuse a no-show, so it does not count toward a block from registering.',
        'events.eventRegistration.mine.view' => 'Read one\'s own registrations for events, a child\'s, or those of the others on a family account where one is an adult on it.',
        'events.eventRegistration.reissuePass' => 'Send a new class pass for any registration, in place of a lost one.',
        'events.eventRegistration.view' => 'Read every person\'s registrations for events, as the person page\'s registrations and activity read them.',
        'events.eventRegistrationMessage.create' => 'Write about any person\'s registration for a class, to its person\'s side and its instructors alike. The person, a guardian and whoever registered them write to the instructors, and an instructor named on the class writes to them, until a set number of days after its last meeting.',
        'events.eventRegistrationMessage.view' => 'Read the messages about any person\'s registration for a class, with who each message was sent to and where each stands. The person\'s side and the instructors named on the class read their own thread, without where it was sent.',
        'events.eventRoster.view' => 'See an event\'s roster: who is registered and their attendance. An instructor of the class holds it for that class alone, and is given of each person only what taking attendance needs.',
        'events.eventText.edit' => 'Change the text about a general event and its picture, and set the links an event lists of its own, and nothing else of it: not its price, its seats, its refund terms, whether it is private or where it is posted. An instructor of the event holds it for that event alone, while their powers over it last. A class\'s text and picture are its course\'s; its links are its own.',
        'events.eventWaitlistEntry.delete' => 'Take any person off an event\'s waitlist, which declines a seat offered to them.',
        'events.instructorApplication.view' => 'Read instructor applications: one\'s own, or every one for a role that sees events.',
        'events.noShowAppeal.decline' => 'Decline a person\'s appeal of a no-show.',
        'events.registrationBlock.approve' => 'Approve a block from registering that no-shows have brought about.',
        'events.registrationBlock.decline' => 'Decline a block from registering that no-shows have brought about.',
        'events.registrationBlock.end' => 'End a block from registering early.',
        'events.signatureRequest.create' => 'Make a signature request for the person who shows a badge or a class pass at a check-in tablet, to sign what the tablet\'s place requires. A check-in tablet\'s key holds it for every record, pointed at a class or not.',
        'events.teachingOffer.view' => 'Read offers to teach: one\'s own, or every one for a role that sees events.',
        'events.timeEntry.view' => 'Read when each instructor of a class really started and stopped each meeting: a role that sees events, and the instructors of the class.',
        'events.waitlistPurchase.create' => 'Take a seat offered from an event\'s waitlist for any person on it.',
        'members.activity.view' => 'Read a person\'s activity, one list in time order. Each type of line needs its own permission as well. No relationship gives it, so the list is an admin\'s.',
        'members.adminMessage.create' => 'Write to one person from their page: a message on the channels they chose, kept with who wrote it.',
        'members.agreementSignature.view' => 'Read the agreements a person has signed and which of them are current.',
        'members.courseField.edit' => 'Set a student\'s fields that their course lists. Held only within a course, where it reaches the holder\'s students through that course and the fields that course lists; held anywhere else, it gives nothing.',
        'members.dateOfBirth.edit' => 'Correct another person\'s date of birth, and save an age where none is on record. Nobody changes their own.',
        'members.identityCheck.create' => 'Record that a person\'s identity document was looked at in person: its type, by whom and when. Nobody records their own.',
        'members.identityCheck.view' => 'List the identity checks recorded for a person: each one\'s type, who checked and when.',
        'members.itemUnit.view' => 'Read the units of the extra services and who has each.',
        'members.itemWaitlistEntry.delete' => 'Leave the waitlist of an extra service, which declines a unit offered: one\'s own, that of the person one pays for, or any for a role that edits people\'s records.',
        'members.legalName.edit' => 'Correct another person\'s legal name, one an ID check accepted among them. Nobody corrects their own.',
        'members.person.changeSignInAddress' => 'Change another person\'s sign-in address, after checking a photo ID.',
        'members.affiliation.create' => 'Record that a person holds an affiliation for a lower price, such as student, and the day it runs out. Nobody records their own.',
        'members.affiliation.end' => 'End a person\'s affiliation for a lower price early, with a reason.',
        'members.affiliation.view' => 'List the affiliations recorded for a person, with who recorded and ended each and why.',
        'members.affiliationType.delete' => 'Retire an affiliation type, so it is offered to no new affiliation or discount.',
        'members.person.create' => 'Start a new person\'s record.',
        'members.person.merge' => 'Merge two records where neither has a sign-in.',
        'members.person.mergeWithSignIn' => 'Merge two records where either has a sign-in.',
        'members.personalToken.delete' => 'Revoke any person\'s personal token.',
        'members.personalToken.mine.delete' => 'Revoke one\'s own personal token.',
        'members.personalToken.mine.view' => 'Read one\'s own personal tokens, never a token itself.',
        'members.personalToken.view' => 'Read any person\'s personal tokens, never a token itself.',
        'members.plan.view' => 'Read the plans.',
        'members.privatePhoto.edit' => 'Keep a person\'s private photo, taken by the organization in person, in place of the one before. Nothing removes one, and nobody sets their own.',
        'members.recurringItem.create' => 'Assign a unit of an extra service to a person, end a holding or move it.',
        'members.secondFactor.reset' => 'Reset a person\'s second factor.',
        'members.signInSession.delete' => 'End any person\'s sign-in session.',
        'members.signInSession.mine.delete' => 'End one\'s own sign-in session.',
        'members.signInSession.mine.view' => 'Read one\'s own sign-in sessions.',
        'members.signInSession.view' => 'Read any person\'s sign-in sessions.',
        // Switched off with the website directory's routes (routes/api/personProfile.php).
        // 'members.websiteDirectory.view' => 'Search the website directory. Every person in good standing or in their grace period has it, and no API key does.',
        'messages.broadcast.view' => 'Read the broadcasts, written and sent.',
        'messages.directorySync.view' => 'Read the directory syncs.',
        'messages.document.view' => 'Read every document, whatever its audience.',
        'messages.mailingList.view' => 'Read the mailing lists.',
        'messages.mailingListMember.view' => 'Read who is on a mailing list.',
        'messages.message.view' => 'Read the record of the messages sent to a person.',
        'messages.notification.view' => 'Read the catalogue of notifications.',
        'messages.textConsent.delete' => 'Withdraw a person\'s consent to be sent texts, one\'s own or, at a person\'s word, theirs.',
        'money.account.view' => 'Read a payer\'s account: what is billed, when, and what is owed.',
        'money.accountingExport.view' => 'Export the ledger as a plain file for the books.',
        'money.billerSwitch.view' => 'Read shadow billing, the matching of saved cards and which memberships are switched.',
        'money.billingRun.view' => 'Read the billing runs and what each charged.',
        'money.charge.settle' => 'Settle manually a charge that could not be settled, as the payment company\'s own records show it.',
        'money.dispute.edit' => 'Answer a dispute and note it.',
        'money.dispute.view' => 'Read the disputes a payment company reported.',
        'money.heldPayment.assign' => 'Give a payment that arrived for no member to the member it was for. Refunding such a payment instead needs the permission to refund a payment.',
        'money.heldPayment.view' => 'Read the payments that arrived for no member on record.',
        'money.instructorEarning.approve' => 'Approve what an instructor earned for a class, with a recent reauthentication. The treasurer approves their own as anyone\'s.',
        'money.instructorEarning.correct' => 'Set the figure an instructor is to have for a class, with a reason and a recent reauthentication.',
        'money.instructorPayment.create' => 'Record a payment made to an instructor outside the system, with a recent reauthentication.',
        'money.instructorPayment.void' => 'Void a recorded payment to an instructor, with a recent reauthentication.',
        'money.invoice.create' => 'Create an invoice manually.',
        'money.invoiceAdjustment.create' => 'Void or waive a line of an invoice, by a new row that names it.',
        'money.payment.create' => 'Record a payment made outside the system, by cash or check.',
        'money.legacySubscription.view' => 'Read a legacy subscription a payment company runs for a member.',
        'money.outsideSale.view' => 'Read the sales a register or a payment company charged outside the system.',
        'money.payArrangement.delete' => 'Clear how the instructors of a course\'s classes, or of one class, are paid.',
        'money.payArrangement.edit' => 'Set how the instructors of a course\'s classes, or of one class, are paid, and each instructor\'s share of a class.',
        'money.paymentMethod.view' => 'Read a payer\'s saved method, by its hints.',
        'money.reconciliation.view' => 'Read how what the payment companies report agrees with the ledger.',
        'money.taxClass.edit' => 'Add a tax or a rate to the tax table, or say what it applies to.',
        'money.taxTable.view' => 'Read the tax table: each tax, its rate and what it applies to.',
        'money.timeEntry.correct' => 'Correct when an instructor started or stopped a meeting, with a reason, at any time, with a recent reauthentication.',
        'reports.metric.view' => 'Read the numbers to watch, each one count with its written definition. A number is shown only to a person who may read everything it counts.',
        'reports.reportRun.exportPersonalData' => 'Export personal data, by any path. No action asks for it alone.',
        'system.auditEntry.view' => 'Read the audit trail.',
        'system.backup.view' => 'See the last successful backup and the last tested restore, and whether the backup is out of date.',
        'system.callerAddress.state' => 'State the address of the person a call is made for. It is the one permission a frontend\'s API key has. No action asks for it: the server checks it on each call that states an address.',
        'system.checkoutAlert.view' => 'Read the status of the checkout guard: attempts counted, and whether checkout is paused.',
        'system.client.view' => 'Read the registered clients.',
        'system.importRun.view' => 'Read the import runs and their comparisons.',
        'system.incomingWebhook.view' => 'Read the log of incoming webhooks, stored messages included.',
        'system.integrationKey.view' => 'Read the API keys and the health of each.',
        'system.jobQueueItem.retry' => 'Try a failed item of the job queue again.',
        'system.logEntry.view' => 'Search the logs.',
        'system.plugin.view' => 'Open the list of plugins and a plugin\'s page. It shows nothing by itself: each section of the page needs its own permission as well, and a plugin of which the person may see no section is refused.',
        'system.pluginSetting.edit' => 'Change a plugin\'s keys and settings.',
        'system.role.view' => 'Read the roles, who has each, and what a person may do and which role gives it.',
        'system.search.mine.view' => 'Search across the system for what one may read. It gives no record by itself: each type is searched only for a caller who may list it, and each result is read as that record\'s own page reads it.',
        'system.search.view' => 'Search across the system. It gives no record by itself: each type is searched only for a caller who may list it, and each result is read as that record\'s own page reads it.',
        'system.searchState.rebuild' => 'Rebuild the search index from the records, for one group or for all.',
        'system.searchState.view' => 'Read the status of search: whether it is set up and working, and how much each group\'s index holds.',
        'system.setting.view' => 'Read the system settings. A secret shows only whether it is set.',
        'system.signIn.pass' => 'Pass on what a person typed to sign in, to give a reauthentication or to change how they sign in, to the actions only the organization\'s own frontend may call. It marks a frontend\'s API key, which has it beside the permission to state the caller\'s address and names the one client it serves. No action asks for it of a person: the server checks it on the API key alone, and a person has it only so as to give it to an API key.',
        'system.webhookDelivery.replay' => 'Resend an outgoing webhook delivery.',
        'system.webhookDelivery.view' => 'Read the delivery log of outgoing webhooks.',
        'system.webhookSubscription.view' => 'Read the outgoing webhook subscriptions.',
        'system.globalAdmin' => 'Everything any permission lets a person do, at every record, and any permission added later: giving, changing and ending a person\'s role, and creating, changing and deleting a role and what it may do, among them.',
    ];

    /**
     * The words a screen shows for a key, where the default (the action's word and the resource's noun in the
     * plural) would mislead: every named verb, and a standard action known by another word.
     *
     * @var array<string, string>
     */
    public const array WORDS = [
        'access.access.check' => 'Check access at a reader',
        'access.accessCard.create' => 'Assign an access card',
        'access.accessCard.delete' => 'Unassign an access card',
        'access.area.returnToService' => 'Return an area to service',
        'access.area.takeOutOfService' => 'Take an area out of service',
        'access.badgeEnrollment.delete' => 'Revoke a phone enrolled for a badge',
        'access.badgeEnrollment.mine.create' => 'Enroll a phone for their badge',
        'access.hardware.installRelease' => 'Order a software update',
        'access.hardware.unlock' => 'Unlock and lock hardware',
        'access.hardwareRelease.edit' => 'Upload a software release',
        'access.presence.view' => 'See who is in the building',
        'access.tool.returnToService' => 'Return a tool to service',
        'access.tool.takeOutOfService' => 'Take a tool out of service',
        'access.toolSession.end' => 'End a tool session',
        'certifications.certificationDocument.create' => 'Make a document from a certification',
        'certifications.certificationHolding.create' => 'Grant a certification',
        'certifications.certificationHolding.revoke' => 'Revoke a certification',
        'events.calendarFeed.mine.resetAddress' => 'Reset their calendar feed\'s address',
        'events.checkInSignatureRequest.create' => 'Make a signature request at check-in',
        'events.checkInTablet.create' => 'Point a tablet at a class',
        'events.checkInTablet.delete' => 'Release a tablet from a class',
        'events.classRequest.delete' => 'Withdraw a class request',
        'events.classRequest.mine.create' => 'Ask for a class',
        'events.classReview.mine.edit' => 'Withdraw permission to quote a review',
        'events.classReview.mine.submit' => 'Answer a class review',
        'events.classReview.mine.view' => 'Read one\'s own class review',
        'events.classReviewSummary.mine.view' => 'Read the reviews of a course one teaches',
        'events.closure.create' => 'Declare a closure',
        'events.closure.lift' => 'Lift a closure',
        'events.courseInstructor.create' => 'Add an instructor to a course',
        'events.courseInstructor.delete' => 'Take an instructor off a course',
        'events.courseInstructor.edit' => 'Mark a course instructor active or not',
        'events.event.cancel' => 'Cancel an event',
        'events.event.message' => 'Message the people registered',
        'events.event.mine.create' => 'Schedule a class of a course they teach',
        'events.event.mine.view' => 'View the events they may come to',
        'events.event.publish' => 'Publish an event',
        'events.event.repeat' => 'Repeat an event',
        'events.event.submitAttendance' => 'Submit a class\'s attendance',
        'events.event.view' => 'View every event',
        'events.eventAttendance.edit' => 'Take attendance',
        'events.eventChangeRequest.approve' => 'Approve an event change request',
        'events.eventChangeRequest.decline' => 'Decline an event change request',
        'events.eventChangeRequest.mine.create' => 'Ask for a class to be moved or canceled',
        'events.eventChangeRequest.mine.delete' => 'Withdraw an event change request',
        'events.eventCheckIn.create' => 'Check a person in',
        'events.eventPurchase.delete' => 'Cancel an unfinished purchase of seats',
        'events.eventRegistration.cancel' => 'Cancel a registration',
        'events.eventRegistration.changePricingLevel' => 'Change a registration\'s option',
        'events.eventRegistration.clearNoShowExcuse' => 'Clear a no-show\'s excuse',
        'events.eventRegistration.create' => 'Register a person',
        'events.eventRegistration.excuseNoShow' => 'Excuse a no-show',
        'events.eventRegistration.mine.acknowledgeNoShow' => 'Acknowledge a no-show warning',
        'events.eventRegistration.mine.confirmAddress' => 'Confirm a registration\'s address',
        'events.eventRegistration.mine.create' => 'Register for an event',
        'events.eventRegistration.reissuePass' => 'Send a new class pass',
        'events.eventRegistrationSearch.view' => 'Find a registration by a typed name',
        'events.eventRoster.view' => 'View rosters, with photos',
        'events.eventWaitlistEntry.delete' => 'Take a person off the waitlist',
        'events.eventWalkInCode.mine.create' => 'Add a walk-in',
        'events.instructorApplication.accept' => 'Accept an instructor application',
        'events.instructorApplication.decline' => 'Decline an instructor application',
        'events.instructorApplication.mine.create' => 'Apply to teach',
        'events.instructorApplication.mine.delete' => 'Withdraw an instructor application',
        'events.noShowAppeal.decline' => 'Decline a no-show appeal',
        'events.noShowAppeal.mine.create' => 'Appeal a no-show',
        'events.registrationBlock.approve' => 'Approve a registration block',
        'events.registrationBlock.decline' => 'Decline a registration block',
        'events.registrationBlock.end' => 'End a registration block',
        'events.registrationBlock.view' => 'View no-shows and registration blocks',
        'events.signatureRequest.create' => 'Make a tablet\'s signature request',
        'events.teachingOffer.accept' => 'Accept an offer to teach',
        'events.teachingOffer.decline' => 'Decline an offer to teach',
        'events.teachingOffer.mine.create' => 'Offer to teach',
        'events.teachingOffer.mine.delete' => 'Withdraw an offer to teach',
        'events.timeEntry.mine.end' => 'End class',
        'events.timeEntry.mine.start' => 'Start class',
        'events.waitlistPurchase.create' => 'Take a seat offered from the waitlist',
        'members.adminMessage.create' => 'Message a person',
        'members.agreementSignature.edit' => 'Attach the scan of a paper agreement',
        'members.agreementSignature.mine.create' => 'Sign an agreement',
        'members.dateOfBirth.edit' => 'Correct a date of birth',
        'members.freeMonthGrant.create' => 'Give free months',
        'members.freeMonthGrant.delete' => 'Take free months back',
        'members.guardian.create' => 'Add a guardian',
        'members.guardian.delete' => 'Remove a guardian',
        'members.identityCheck.create' => 'Record an ID check',
        'members.importRefresh.create' => 'Refresh a person from the old member system',
        'members.importRefresh.view' => 'See whether a refresh finished',
        'members.item.create' => 'Create items, with their prices',
        'members.item.edit' => 'Edit items, with their prices',
        'members.itemWaitlistEntry.delete' => 'Take a person off an item\'s waitlist',
        'members.itemWaitlistEntry.mine.create' => 'Join an item\'s waitlist',
        'members.joining.mine.create' => 'Start a membership purchase',
        'members.legalName.edit' => 'Correct a legal name',
        'members.affiliation.create' => 'Record an affiliation',
        'members.affiliation.end' => 'End an affiliation early',
        'members.affiliationType.delete' => 'Retire affiliation types',
        'members.linkSession.mine.delete' => 'End the link session',
        'members.membership.cancel' => 'Cancel a membership',
        'members.membership.create' => 'Assign a membership',
        'members.membership.end' => 'End a membership early',
        'members.membership.reactivate' => 'Take a cancellation back',
        'members.membershipInvitation.delete' => 'Cancel an invitation to a plan',
        'members.membershipInvitation.mine.accept' => 'Accept an invitation to a plan',
        'members.membershipInvitation.mine.decline' => 'Decline an invitation to a plan',
        'members.membershipInvitation.mine.view' => 'View an invitation to a plan',
        'members.membershipPerson.create' => 'Add a person to a plan',
        'members.membershipPerson.delete' => 'Take a person off a plan',
        'members.membershipPlanChange.create' => 'Change a membership\'s plan',
        'members.membershipPlanChange.delete' => 'Remove a scheduled change of plan',
        'members.paperSignature.create' => 'Record an agreement signed on paper',
        'members.person.changeSignInAddress' => 'Change a person\'s sign-in address',
        'members.person.identify' => 'Identify a person from a scan',
        'members.person.merge' => 'Merge two people',
        'members.person.mergeWithSignIn' => 'Merge two people where either can sign in',
        'members.person.mine.edit' => 'Edit the record',
        'members.person.mine.view' => 'View the record',
        'members.person.reinstate' => 'Reinstate a person',
        'members.person.suspend' => 'Suspend a person',
        'members.personalToken.delete' => 'Revoke personal tokens',
        'members.personalToken.mine.create' => 'Make a personal token',
        'members.personalToken.mine.delete' => 'Revoke their own tokens',
        'members.personalToken.mine.view' => 'View their own tokens',
        'members.personalToken.view' => 'View another person\'s tokens',
        'members.plan.create' => 'Create plans, with their prices',
        'members.plan.edit' => 'Edit plans, with their prices',
        'members.privatePhoto.edit' => 'Set a private photo',
        'members.recurringItem.create' => 'Assign an item to a person',
        'members.recurringItem.mine.end' => 'End a recurring item',
        'members.recurringItem.mine.previewTake' => 'See what taking an item would charge',
        'members.recurringItem.mine.renew' => 'Renew a recurring item',
        'members.recurringItem.mine.take' => 'Take an item for themselves or a person they pay for',
        'members.referralCode.edit' => 'Get a person\'s referral code',
        'members.secondFactor.reset' => 'Reset a person\'s second factor',
        'members.signIn.mine.create' => 'Sign in again, and set up a second factor',
        'members.signIn.mine.delete' => 'Remove an authenticator or a passkey, and end the token in use',
        'members.signIn.mine.edit' => 'Change their password',
        'members.signIn.mine.requestReauthentication' => 'Ask for a reauthentication',
        'members.signIn.mine.view' => 'See their own sign-in security',
        'members.signInSession.delete' => 'End sign-in sessions',
        'members.signInSession.mine.delete' => 'End their own sign-in sessions',
        'messages.addressSubscription.mine.confirm' => 'Confirm a mailing list sign-up',
        'messages.announcement.create' => 'Post announcements',
        'messages.broadcast.cancelSend' => 'Cancel a broadcast\'s send',
        'messages.broadcast.send' => 'Send a broadcast',
        'messages.chatAccount.create' => 'Link a person\'s chat account',
        'messages.chatAccount.delete' => 'Unlink a person\'s chat account',
        'messages.document.mine.view' => 'View the documents meant for them',
        'messages.document.view' => 'View every document',
        'messages.documentSigning.delete' => 'Stop requiring a document to be signed',
        'messages.documentSigning.edit' => 'Require a document to be signed',
        'messages.documentVersion.create' => 'Publish a version of a document',
        'messages.phoneConfirmation.mine.answer' => 'Answer the code texted to them',
        'messages.phoneConfirmation.mine.create' => 'Confirm their phone number',
        'messages.textConsent.delete' => 'Withdraw a person\'s consent to texts',
        'messages.textConsent.mine.edit' => 'Give consent to texts',
        'money.account.chargeDue' => 'Charge an account now',
        'money.accountingExport.view' => 'Run the accounting export',
        'money.billerSwitch.recordHandedOverMethods' => 'Record saved methods a payment company handed over',
        'money.billerSwitch.switchBiller' => 'Switch who bills a membership or an item',
        'money.billerSwitch.view' => 'View billing switches, and what this system would have charged',
        'money.charge.settle' => 'Settle a charge by hand',
        'money.checkout.create' => 'Start a checkout',
        'money.creditPayoutOrder.confirm' => 'Confirm a credit payout',
        'money.creditPayoutOrder.create' => 'Order a person\'s credit paid out',
        'money.discountCodeClaim.delete' => 'Release a discount code\'s claim',
        'money.discountCodeClaim.view' => 'View a discount code\'s claims',
        'money.dispute.edit' => 'Note a dispute',
        'money.graceExtension.delete' => 'Clear an extension of grace',
        'money.graceExtension.edit' => 'Extend a membership\'s grace',
        'money.heldPayment.assign' => 'Assign a held payment',
        'money.instructorEarning.approve' => 'Approve an instructor\'s earning',
        'money.instructorEarning.correct' => 'Correct an instructor\'s earning',
        'money.instructorPayment.create' => 'Record a payment to an instructor',
        'money.instructorPayment.void' => 'Void a payment to an instructor',
        'money.invoice.create' => 'Raise an invoice',
        'money.invoice.pay' => 'Charge an invoice to a saved method',
        'money.invoiceAdjustment.create' => 'Adjust an invoice',
        'money.legacySubscription.edit' => 'Link a legacy subscription to a membership',
        'money.legacySubscription.end' => 'End a legacy subscription',
        'money.membershipRenewal.delete' => 'Set a membership to be charged again, or to renew again',
        'money.membershipRenewal.edit' => 'Set a membership to renew by invoice',
        'money.payArrangement.delete' => 'Clear a class\'s own pay arrangement',
        'money.payArrangement.edit' => 'Set what instructors are paid',
        'money.payment.create' => 'Record a payment made outside',
        'money.payment.edit' => 'Set a payment\'s company reference',
        'money.payment.releaseCredit' => 'Release credit held for a decision',
        'money.paymentMethod.mine.delete' => 'Remove a saved payment method',
        'money.paymentMethod.mine.replace' => 'Replace their saved payment method',
        'money.paymentMethod.mine.save' => 'Save a payment method',
        'money.recoveryCase.close' => 'Close a recovery case',
        'money.recoveryCase.edit' => 'Note a recovery case',
        'money.recoveryCase.hold' => 'Hold a recovery case',
        'money.recoveryCase.release' => 'Release a held recovery case',
        'money.recoveryCase.view' => 'View recovery cases',
        'money.refund.create' => 'Record a refund made outside',
        'money.refundOrder.confirm' => 'Confirm a refund order',
        'money.refundOrder.create' => 'Order a refund',
        'money.refundOrder.settle' => 'Settle a refund by hand',
        'money.timeEntry.correct' => 'Correct an instructor\'s time entry',
        'reports.reportRun.create' => 'Run reports',
        'reports.reportRun.exportPersonalData' => 'Export a report\'s personal data',
        'reports.reportSchedule.create' => 'Schedule reports to be sent',
        'system.blockedAddress.create' => 'Block an address',
        'system.blockedAddress.delete' => 'Unblock an address',
        'system.callerAddress.state' => 'Pass on the network address of a signed-in person',
        'system.checkoutState.pause' => 'Pause the public checkout',
        'system.checkoutState.resume' => 'Resume the public checkout',
        'system.globalAdmin' => 'All permissions',
        'system.importLink.create' => 'Link an imported record to a person',
        'system.importLink.delete' => 'Unlink an imported record',
        'system.importRun.create' => 'Start an import run',
        'system.importRun.settleGoneRecord' => 'Settle a record the source no longer gives',
        'system.incomingWebhook.replay' => 'Replay an incoming webhook',
        'system.integrationKey.delete' => 'Revoke API keys',
        'system.integrationKey.replace' => 'Replace an API key',
        'system.feedbackReport.close' => 'Close a feedback report',
        'system.feedbackReport.mine.create' => 'Send feedback',
        'system.feedbackReport.reopen' => 'Reopen a feedback report',
        'system.jobQueueItem.retry' => 'Retry a failed job',
        'system.plugin.disable' => 'Turn a plugin off',
        'system.plugin.enable' => 'Turn a plugin on',
        'system.taskList.edit' => 'Edit a task list\'s settings',
        'system.task.mine.edit' => 'Assign a task and add a note to it',
        'system.task.mine.resolve' => 'Resolve a system fault or a security event',
        'system.task.mine.view' => 'View the task lists and their tasks',
        'system.role.mine.view' => 'View what they may do, and which role gives it',
        'system.scheduledJob.create' => 'Schedule jobs',
        'system.search.mine.view' => 'Search what they may see',
        'system.search.view' => 'Use the search',
        'system.searchState.rebuild' => 'Rebuild the search index',
        'system.setting.delete' => 'Put a setting back to its default',
        'system.signIn.pass' => 'Pass on what a person typed to sign in',
        'system.webhookDelivery.replay' => 'Replay a webhook delivery',
    ];

    /**
     * A resource's noun in the plural, by the resource, where its name split into words would not read.
     *
     * @var array<string, string>
     */
    public const array NOUNS = [
        'access.access' => 'access',
        'access.accessRecord' => 'access records',
        'access.hardware' => 'hardware',
        'access.presence' => 'who is in the building',
        'certifications.certificationDocument' => 'a certification\'s documents',
        'certifications.certificationHolding' => 'certification holdings',
        'events.calendarFeed' => 'their calendar feed',
        'events.checkInSignatureRequest' => 'signature requests at check-in',
        'events.checkInTablet' => 'check-in tablets',
        'events.classScheduling' => 'what they may schedule',
        'events.courseText' => 'a course\'s text and picture',
        'events.demand' => 'the demand for classes',
        'events.eventArea' => 'the areas an event can use',
        'events.eventAttendance' => 'attendance',
        'events.eventChangeRequest' => 'event change requests',
        'events.eventChangeRequestList' => 'the list of every change request',
        'events.eventCheckIn' => 'check-ins',
        'events.eventPublisher' => 'event listing places',
        'events.eventPurchase' => 'event purchases',
        'events.eventRegistration' => 'registrations',
        'events.eventRegistrationMessage' => 'messages about registrations',
        'events.eventRegistrationSearch' => 'registrations by a typed name',
        'events.eventRoster' => 'rosters',
        'events.eventText' => 'an event\'s text, links and picture',
        'events.eventWaitlistEntry' => 'waitlist entries',
        'events.eventWalkInCode' => 'walk-in codes',
        'events.noShowAppeal' => 'no-show appeals',
        'events.classReview' => 'class reviews',
        'events.classReviewSummary' => 'review summaries',
        'events.signatureRequest' => 'a tablet\'s signature requests',
        'events.timeEntry' => 'time entries',
        'events.waitlistPurchase' => 'seats offered from the waitlist',
        'members.activity' => 'people\'s activity',
        'members.adminMessage' => 'messages from admins',
        'members.agreementSignature' => 'signed agreements',
        'members.appData' => 'app data',
        'members.courseField' => 'a course\'s fields for its students',
        'members.dateOfBirth' => 'dates of birth',
        'members.freeMonthGrant' => 'free months',
        'members.identityCheck' => 'ID checks',
        'members.importRefresh' => 'refreshes from the old member system',
        'members.itemUnit' => 'item units',
        'members.itemWaitlistEntry' => 'item waitlist entries',
        'members.joining' => 'a membership purchase',
        'members.legalName' => 'legal names',
        'members.linkSession' => 'the link session',
        'members.membershipPerson' => 'people on a plan',
        'members.membershipPlanChange' => 'changes of plan',
        'members.paperSignature' => 'agreements signed on paper',
        'members.person' => 'people',
        'members.personList' => 'the list of people',
        'members.personPhoto' => 'people\'s photos',
        'members.personReferral' => 'one person\'s referrals',
        'members.privatePhoto' => 'private photos',
        'members.affiliation' => 'affiliations',
        'members.affiliationType' => 'affiliation types',
        'members.recurringItem' => 'recurring items',
        'members.referralCode' => 'referral codes',
        'members.secondFactor' => 'second factors',
        'members.signIn' => 'their own sign-in',
        'members.signInSession' => 'sign-in sessions',
        'members.signatureRequest' => 'signature requests',
        // Switched off with the website directory's routes (routes/api/personProfile.php).
        // 'members.websiteDirectory' => 'the website directory',
        // 'members.websiteDirectoryListing' => 'their website directory listing',
        'messages.addressSubscription' => 'an address\'s subscriptions',
        'messages.chatChannel' => 'chat channels',
        'messages.chatTransport' => 'chat transports',
        'messages.documentSigning' => 'a document\'s signing',
        'messages.documentVersion' => 'document versions',
        'messages.listSubscription' => 'their mailing list choices',
        'messages.mailingListMember' => 'a mailing list\'s members',
        'messages.message' => 'a person\'s messages',
        'messages.messageTransport' => 'message transports and shared places',
        'messages.notification' => 'notifications',
        'messages.notificationPreference' => 'notification preferences',
        'messages.phoneConfirmation' => 'a phone confirmation',
        'messages.textConsent' => 'consent to texts',
        'money.account' => 'accounts',
        'money.accountingExport' => 'the accounting export',
        'money.billerSwitch' => 'the billing switch',
        'money.charge' => 'charges',
        'money.creditPayoutOrder' => 'credit payout orders',
        'money.graceExtension' => 'extensions of grace',
        'money.heldPayment' => 'held payments',
        'money.instructorEarning' => 'instructors\' earnings',
        'money.instructorPayment' => 'payments to instructors',
        'money.membershipRenewal' => 'how a membership renews',
        'money.outsideSale' => 'the report of sales made outside',
        'money.payArrangement' => 'pay arrangements',
        'money.paymentMethod' => 'saved payment methods',
        'money.reconciliation' => 'the reconciliation report',
        'money.taxClass' => 'tax classes and rates',
        'money.taxTable' => 'the tax table',
        'money.timeEntry' => 'instructors\' time entries',
        'reports.reportRun' => 'report runs',
        'reports.savedView' => 'saved views',
        'system.auditEntry' => 'the audit trail',
        'system.backup' => 'the backup status',
        'system.checkoutAlert' => 'checkout alerts',
        'system.checkoutState' => 'the public checkout',
        'system.client' => 'client apps',
        'system.importLink' => 'links to imported records',
        'system.importRun' => 'import runs',
        'system.integrationKey' => 'API keys',
        'system.job' => 'the system status',
        'system.jobQueueItem' => 'failed jobs',
        'system.logEntry' => 'the log',
        'system.pluginFault' => 'a plugin\'s faults',
        'system.pluginSetting' => 'a plugin\'s settings',
        'system.task' => 'tasks',
        'system.role' => 'roles and permissions',
        'system.search' => 'search',
        'system.searchState' => 'the state of the search index',
        'system.securityEvent' => 'rate limit hits',
        'system.setting' => 'settings',
    ];

    /**
     * The group, an API tag, of a resource no route's path names by the rule, by the resource as
     * `area.resource`, and of each key that is not a resource and an action, by its key.
     *
     * @var array<string, string>
     */
    public const array GROUPS = [
        'events.demand' => 'courses',
        'members.joining' => 'memberships',
        'members.signIn' => 'signIn',
        'money.accountingExport' => 'paymentReports',
        'money.outsideSale' => 'paymentReports',
        'money.reconciliation' => 'paymentReports',
        'system.callerAddress.state' => 'clients',
        'system.globalAdmin' => 'roles',
        'system.signIn.pass' => 'clients',
    ];

    /**
     * The second row of a group, by its tag: its title, the resources (`area.resource`) whose standard
     * permissions are drawn on it, and the verbs' permissions drawn on it, by key.
     *
     * @var array<string, array{title: string, resources: list<string>, permissions: list<string>}>
     */
    public const array SECOND_ROWS = [
        'people' => ['title' => 'Profile fields', 'resources' => ['members.profileField'], 'permissions' => []],
        'affiliations' => ['title' => 'Affiliation types', 'resources' => ['members.affiliationType'], 'permissions' => []],
        'memberships' => ['title' => 'Plans', 'resources' => ['members.plan'], 'permissions' => []],
        'items' => ['title' => 'Item units', 'resources' => ['members.itemUnit'], 'permissions' => []],
        'registrations' => ['title' => 'Check-in', 'resources' => ['events.checkInTablet', 'events.signatureRequest', 'events.eventCheckIn', 'events.checkInSignatureRequest', 'events.eventRegistrationSearch', 'events.eventAttendance'], 'permissions' => ['events.event.submitAttendance']],
        'certifications' => ['title' => 'Certification holdings', 'resources' => ['certifications.certificationHolding'], 'permissions' => []],
        'reports' => ['title' => 'Report schedules', 'resources' => ['reports.reportSchedule'], 'permissions' => []],
        'classReviews' => ['title' => 'Review summaries', 'resources' => ['events.classReviewSummary'], 'permissions' => []],
    ];

    /**
     * The extra ticks, in the order a screen draws them: the tag of the row each is on, its label, the keys it
     * gives and its sentence. A tick on a second row names that row's tag, and its permissions are of that row.
     *
     * @var list<array{tag: string, label: string, permissions: list<string>, sentence: string}>
     */
    public const array TICKS = [
        ['tag' => 'people', 'label' => 'Correct date of birth', 'permissions' => ['members.dateOfBirth.edit'], 'sentence' => 'Never their own. Another admin does.'],
        ['tag' => 'people', 'label' => 'Correct legal name', 'permissions' => ['members.legalName.edit'], 'sentence' => 'Changes a legal name, an ID-checked one with a reason. Never their own once an ID check has accepted it. Another admin does.'],
        ['tag' => 'people', 'label' => 'Set private photo', 'permissions' => ['members.privatePhoto.edit'], 'sentence' => 'Never their own. Another admin does.'],
        ['tag' => 'people', 'label' => 'Course fields', 'permissions' => ['members.courseField.edit'], 'sentence' => 'Sets the fields a course lists, for that course\'s students. Give it with a course\'s instructor certification.'],
        ['tag' => 'people', 'label' => 'Merge', 'permissions' => ['members.person.merge'], 'sentence' => ''],
        ['tag' => 'people', 'label' => 'Merge with sign-in', 'permissions' => ['members.person.mergeWithSignIn'], 'sentence' => 'Joins two records where either person can sign in. One sign-in is kept.'],
        ['tag' => 'people', 'label' => 'Suspend', 'permissions' => ['members.person.suspend', 'members.person.reinstate'], 'sentence' => ''],
        ['tag' => 'people', 'label' => 'Identify', 'permissions' => ['members.person.identify'], 'sentence' => ''],
        ['tag' => 'people', 'label' => 'Message', 'permissions' => ['members.adminMessage.create'], 'sentence' => 'Writes to the person from their page, on the channels they chose, as the admin or as the organization.'],
        ['tag' => 'signIn', 'label' => 'Reset second factor', 'permissions' => ['members.secondFactor.reset'], 'sentence' => ''],
        ['tag' => 'signIn', 'label' => 'Change sign-in address', 'permissions' => ['members.person.changeSignInAddress'], 'sentence' => ''],
        ['tag' => 'affiliations', 'label' => 'End', 'permissions' => ['members.affiliation.end'], 'sentence' => ''],
        ['tag' => 'memberships', 'label' => 'Assign', 'permissions' => ['members.membership.create', 'members.freeMonthGrant.create', 'members.freeMonthGrant.delete'], 'sentence' => ''],
        ['tag' => 'memberships', 'label' => 'Cancel', 'permissions' => ['members.membership.cancel', 'members.membership.reactivate'], 'sentence' => ''],
        ['tag' => 'memberships', 'label' => 'End', 'permissions' => ['members.membership.end'], 'sentence' => ''],
        ['tag' => 'payments', 'label' => 'Release credit', 'permissions' => ['money.payment.releaseCredit'], 'sentence' => ''],
        ['tag' => 'creditPayouts', 'label' => 'Confirm payout', 'permissions' => ['money.creditPayoutOrder.confirm'], 'sentence' => ''],
        ['tag' => 'charges', 'label' => 'Charge saved method', 'permissions' => ['money.invoice.pay'], 'sentence' => ''],
        ['tag' => 'charges', 'label' => 'Settle by hand', 'permissions' => ['money.charge.settle'], 'sentence' => 'For a charge that is stuck: records what the payment company\'s own records show, taken or not taken.'],
        ['tag' => 'billing', 'label' => 'Charge now', 'permissions' => ['money.account.chargeDue'], 'sentence' => ''],
        ['tag' => 'recovery', 'label' => 'Hold', 'permissions' => ['money.recoveryCase.hold', 'money.recoveryCase.release'], 'sentence' => ''],
        ['tag' => 'recovery', 'label' => 'Close', 'permissions' => ['money.recoveryCase.close'], 'sentence' => ''],
        ['tag' => 'refunds', 'label' => 'Confirm refund', 'permissions' => ['money.refundOrder.confirm'], 'sentence' => ''],
        ['tag' => 'refunds', 'label' => 'Settle refund', 'permissions' => ['money.refundOrder.settle'], 'sentence' => ''],
        ['tag' => 'paymentReports', 'label' => 'Accounting export', 'permissions' => ['money.accountingExport.view'], 'sentence' => ''],
        ['tag' => 'legacySubscriptions', 'label' => 'Assign held payment', 'permissions' => ['money.heldPayment.assign'], 'sentence' => 'Records a payment that matched no membership as paid toward the membership it was for.'],
        ['tag' => 'legacySubscriptions', 'label' => 'End', 'permissions' => ['money.legacySubscription.end'], 'sentence' => ''],
        ['tag' => 'billingSwitch', 'label' => 'Record handed over methods', 'permissions' => ['money.billerSwitch.recordHandedOverMethods'], 'sentence' => ''],
        ['tag' => 'billingSwitch', 'label' => 'Switch biller', 'permissions' => ['money.billerSwitch.switchBiller'], 'sentence' => ''],
        ['tag' => 'instructorPay', 'label' => 'Approve earnings', 'permissions' => ['money.instructorEarning.approve', 'money.instructorEarning.correct'], 'sentence' => ''],
        ['tag' => 'instructorPay', 'label' => 'Correct time', 'permissions' => ['money.timeEntry.correct'], 'sentence' => ''],
        ['tag' => 'instructorPay', 'label' => 'Void payment', 'permissions' => ['money.instructorPayment.void'], 'sentence' => ''],
        ['tag' => 'events', 'label' => 'Publish', 'permissions' => ['events.event.publish'], 'sentence' => ''],
        ['tag' => 'events', 'label' => 'Cancel', 'permissions' => ['events.event.cancel'], 'sentence' => ''],
        ['tag' => 'events', 'label' => 'Message', 'permissions' => ['events.event.message'], 'sentence' => ''],
        ['tag' => 'events', 'label' => 'Repeat', 'permissions' => ['events.event.repeat'], 'sentence' => ''],
        ['tag' => 'registrations', 'label' => 'Cancel', 'permissions' => ['events.eventRegistration.cancel'], 'sentence' => ''],
        ['tag' => 'registrations', 'label' => 'Change option', 'permissions' => ['events.eventRegistration.changePricingLevel'], 'sentence' => ''],
        ['tag' => 'registrations', 'label' => 'Reissue pass', 'permissions' => ['events.eventRegistration.reissuePass'], 'sentence' => ''],
        ['tag' => 'registrations', 'label' => 'Submit attendance', 'permissions' => ['events.event.submitAttendance'], 'sentence' => ''],
        ['tag' => 'teachingOffers', 'label' => 'Decide', 'permissions' => ['events.teachingOffer.accept', 'events.teachingOffer.decline'], 'sentence' => ''],
        ['tag' => 'instructorApplications', 'label' => 'Decide', 'permissions' => ['events.instructorApplication.accept', 'events.instructorApplication.decline'], 'sentence' => ''],
        ['tag' => 'eventChangeRequests', 'label' => 'Decide', 'permissions' => ['events.eventChangeRequest.approve', 'events.eventChangeRequest.decline'], 'sentence' => ''],
        ['tag' => 'noShows', 'label' => 'Decide', 'permissions' => ['events.registrationBlock.approve', 'events.registrationBlock.decline', 'events.registrationBlock.end', 'events.eventRegistration.excuseNoShow', 'events.eventRegistration.clearNoShowExcuse', 'events.noShowAppeal.decline'], 'sentence' => ''],
        ['tag' => 'closures', 'label' => 'Lift', 'permissions' => ['events.closure.lift'], 'sentence' => ''],
        ['tag' => 'certifications', 'label' => 'Revoke', 'permissions' => ['certifications.certificationHolding.revoke'], 'sentence' => ''],
        ['tag' => 'access', 'label' => 'Reader', 'permissions' => ['access.access.check', 'access.toolSession.end'], 'sentence' => 'For a reader\'s key: checking a scan and ending the tool session it opened. A person can\'t use these.'],
        ['tag' => 'access', 'label' => 'Presence', 'permissions' => ['access.presence.view'], 'sentence' => ''],
        ['tag' => 'hardware', 'label' => 'Update software', 'permissions' => ['access.hardware.installRelease'], 'sentence' => ''],
        ['tag' => 'hardware', 'label' => 'Unlock', 'permissions' => ['access.hardware.unlock'], 'sentence' => 'Unlocks and locks again. Anyone can use the door or the tool until then, and nobody is recorded.'],
        ['tag' => 'tools', 'label' => 'Out of service', 'permissions' => ['access.tool.takeOutOfService', 'access.tool.returnToService'], 'sentence' => ''],
        ['tag' => 'areas', 'label' => 'Out of service', 'permissions' => ['access.area.takeOutOfService', 'access.area.returnToService'], 'sentence' => ''],
        ['tag' => 'documents', 'label' => 'Signing', 'permissions' => ['messages.documentSigning.edit', 'messages.documentSigning.delete'], 'sentence' => ''],
        ['tag' => 'broadcasts', 'label' => 'Send', 'permissions' => ['messages.broadcast.send', 'messages.broadcast.cancelSend'], 'sentence' => ''],
        ['tag' => 'reportRuns', 'label' => 'Export personal data', 'permissions' => ['reports.reportRun.exportPersonalData'], 'sentence' => 'Also needed to make a scheduled report that carries personal data.'],
        ['tag' => 'integrationKeys', 'label' => 'Replace', 'permissions' => ['system.integrationKey.replace'], 'sentence' => ''],
        ['tag' => 'plugins', 'label' => 'Change settings', 'permissions' => ['system.pluginSetting.edit'], 'sentence' => ''],
        ['tag' => 'plugins', 'label' => 'Enable', 'permissions' => ['system.plugin.enable', 'system.plugin.disable'], 'sentence' => ''],
        ['tag' => 'hooks', 'label' => 'Replay', 'permissions' => ['system.incomingWebhook.replay', 'system.webhookDelivery.replay'], 'sentence' => ''],
        ['tag' => 'system', 'label' => 'Retry jobs', 'permissions' => ['system.jobQueueItem.retry'], 'sentence' => ''],
        ['tag' => 'imports', 'label' => 'Settle gone record', 'permissions' => ['system.importRun.settleGoneRecord'], 'sentence' => 'Marks as dealt with a record the old member system no longer gives. Its link ends.'],
        ['tag' => 'checkoutGuard', 'label' => 'Pause checkout', 'permissions' => ['system.checkoutState.pause', 'system.checkoutState.resume'], 'sentence' => ''],
        ['tag' => 'search', 'label' => 'Rebuild', 'permissions' => ['system.searchState.rebuild'], 'sentence' => ''],
        ['tag' => 'feedback', 'label' => 'Close', 'permissions' => ['system.feedbackReport.close', 'system.feedbackReport.reopen'], 'sentence' => 'Close a report as done or declined, and reopen one.'],
    ];

    /**
     * The column a standard permission is drawn in, by key, where it is not its action's.
     *
     * @var array<string, string>
     */
    public const array COLUMNS = [];

    /**
     * The sentence of a cell, by `<row name>.<column>`.
     *
     * @var array<string, string>
     */
    public const array CELL_SENTENCES = [
        'registrations.view' => 'The roster shows each person\'s photo. A private photo is shown only with View on People.',
        'closures.create' => 'Declares a closure: cancels the events marked in the period and refunds everyone registered.',
    ];

    /**
     * The sentence under an opened row of a single permission, by key.
     *
     * @var array<string, string>
     */
    public const array PERMISSION_SENTENCES = [
        'events.eventRoster.view' => 'Shows each registered person\'s photo. A private photo is shown only with View on People.',
        'members.membershipPlanChange.create' => 'A change that charges also needs Charge saved method, and one that refunds needs Create on Refunds.',
        'members.recurringItem.create' => 'Without a charge it also needs Create on Invoice adjustments, and with one Charge saved method.',
        'members.person.identify' => 'Uses the scanned code up.',
        'events.signatureRequest.create' => 'For a check-in tablet\'s key. A person can\'t use it.',
        'system.role.view' => 'Roles, who holds them and what each permission is. Changing them needs All permissions.',
        'events.eventArea.view' => 'Also needed to move an event\'s meetings to another area.',
        'messages.messageTransport.view' => 'Also needed to choose where a broadcast goes.',
        'members.personPhoto.view' => 'The photo a person gave. The private photo is shown with View on People.',
        'events.eventChangeRequestList.view' => 'Every request, across all classes.',
        'events.eventChangeRequest.view' => 'The requests of one class.',
        'system.globalAdmin' => 'Everything, and anything added later.',
    ];

    /**
     * The words a screen shows for a pair of relationships that must hold at once, each to the record of its path
     * parameter, by the two relationships in alphabetical order joined by `+`.
     *
     * @var array<string, string>
     */
    public const array PAIR_TITLES = [
        'courseInstructor+own' => 'An instructor of the course, for their own row',
        'instructor+own' => 'An instructor of the class, for their own entry',
    ];

    /**
     * The resources that are a part of a word of a path, by the resource: the word, in the singular, a route
     * declared a part of the resource names above its own part (docs/design.md section 7).
     *
     * @var array<string, string>
     */
    public const array PARTS = [
        'courseText' => 'course',
        'eventAttendance' => 'eventRegistration',
        'eventText' => 'event',
    ];

    /**
     * The heading a screen draws over a run of extra ticks, by the first tick of the run as `<tag>.<label>`.
     *
     * @var array<string, string>
     */
    public const array TICK_HEADINGS = [
        'people.Correct date of birth' => 'Private details',
        'people.Message' => 'Messages from admins',
    ];

    /**
     * @param  array<string, array{mayBeLimitedTo: list<string>}>  $marks  {@see self::MARKS}
     * @param  array<string, string>  $meanings  {@see self::MEANINGS}
     * @param  array<string, string>  $words  {@see self::WORDS}
     * @param  array<string, string>  $nouns  {@see self::NOUNS}
     * @param  array<string, string>  $groups  {@see self::GROUPS}
     * @param  array<string, array{title: string, resources: list<string>, permissions: list<string>}>  $secondRows  {@see self::SECOND_ROWS}
     * @param  list<array{tag: string, label: string, permissions: list<string>, sentence: string}>  $ticks  {@see self::TICKS}
     * @param  array<string, string>  $columns  {@see self::COLUMNS}
     * @param  array<string, string>  $cellSentences  {@see self::CELL_SENTENCES}
     * @param  array<string, string>  $permissionSentences  {@see self::PERMISSION_SENTENCES}
     * @param  array<string, string>  $pairTitles  {@see self::PAIR_TITLES}
     * @param  array<string, string>  $tickHeadings  {@see self::TICK_HEADINGS}
     */
    public function __construct(
        public array $marks = self::MARKS,
        public array $meanings = self::MEANINGS,
        public array $words = self::WORDS,
        public array $nouns = self::NOUNS,
        public array $groups = self::GROUPS,
        public array $secondRows = self::SECOND_ROWS,
        public array $ticks = self::TICKS,
        public array $columns = self::COLUMNS,
        public array $cellSentences = self::CELL_SENTENCES,
        public array $permissionSentences = self::PERMISSION_SENTENCES,
        public array $pairTitles = self::PAIR_TITLES,
        public array $tickHeadings = self::TICK_HEADINGS,
    ) {}

    /**
     * The key of a pair's title among {@see self::PAIR_TITLES}: its relationships in alphabetical order, joined
     * by `+`.
     *
     * @param  array<string, string>  $forEach  The relationship to each path parameter's record.
     */
    public static function pairOf(array $forEach): string
    {
        $relationships = array_values($forEach);
        sort($relationships, SORT_STRING);

        return implode('+', $relationships);
    }
}
