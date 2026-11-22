<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Services\Contract\DeclaredTypes;

/**
 * The permission keys (docs/design.md API-10, PRM-1, PRM-2): the catalogue `x-catalogues.permissions`.
 *
 * An operation declares one of these, or that it is public, on its route. Each key belongs to an area at a
 * level, or stands apart from the levels (PRM-2); some are also given by a relationship to the record
 * (PRM-15). The one permission function decides whether a caller holds one (PRM-11); nothing else reads
 * these facts to decide.
 */
enum Permission: string
{
    /**
     * List and search the people on record.
     *
     * @summary List and search people
     */
    case MembersPersonList = 'members.person.list';

    /**
     * Read one person's record, showing only the fields this caller may see.
     *
     * @summary View a person's record
     */
    case MembersPersonView = 'members.person.view';

    /**
     * See a person's date of birth. No action asks for it alone: it decides whether the date of birth is shown
     * on a person's record.
     *
     * @summary See a person's date of birth
     *
     * @see docs/design.md SEC-6
     */
    case MembersPersonViewAge = 'members.person.viewAge';

    /**
     * Start a new person's record.
     *
     * @summary Create a person's record
     */
    case MembersPersonCreate = 'members.person.create';

    /**
     * Change a person's contact details and emergency contact.
     *
     * @summary Edit a person's contact details and emergency contact
     */
    case MembersPersonUpdate = 'members.person.update';

    /**
     * Change a person's name or date of birth.
     *
     * @summary Correct a person's name or date of birth
     */
    case MembersPersonCorrect = 'members.person.correct';

    /**
     * Merge two records where neither has a sign-in.
     *
     * @summary Merge two records that have no sign-in
     *
     * @see docs/design.md MEM-14
     */
    case MembersPersonMerge = 'members.person.merge';

    /**
     * Merge two records where either has a sign-in.
     *
     * @summary Merge two records where either has a sign-in
     *
     * @see docs/design.md MEM-14, PRM-2
     */
    case MembersPersonMergeWithSignIn = 'members.person.mergeWithSignIn';

    /**
     * Suspend or reinstate a person.
     *
     * @summary Suspend or reinstate a person
     *
     * @see docs/design.md MEM-10, PRM-2
     */
    case MembersPersonSuspend = 'members.person.suspend';

    /**
     * Bring one person's record up to date from the import source on the spot.
     *
     * @summary Refresh a person's record from the import source
     *
     * @see docs/design.md MIG-29
     */
    case MembersPersonRefresh = 'members.person.refresh';

    /**
     * Add or remove a guardian on a person's record.
     *
     * @summary Add or remove a person's guardian
     *
     * @see docs/design.md AGE-8
     */
    case MembersGuardianManage = 'members.guardian.manage';

    /**
     * List and search memberships.
     *
     * @summary List and search memberships
     */
    case MembersMembershipList = 'members.membership.list';

    /**
     * Read a person's memberships, their standing and their household.
     *
     * @summary View a person's memberships and household
     */
    case MembersMembershipView = 'members.membership.view';

    /**
     * Assign a membership, sponsored without charge or to be paid, give one free months and take them back,
     * and end one early.
     *
     * @summary Assign a membership, give free months or end one early
     *
     * @see docs/design.md MEM-11, PAY-73
     */
    case MembersMembershipAssign = 'members.membership.assign';

    /**
     * Read the plans.
     *
     * @summary View the membership plans
     */
    case MembersPlanView = 'members.plan.view';

    /**
     * Make one's own personal access tokens, read and end the token and the session in use, and ask for a
     * reauthentication.
     *
     * @summary Make personal tokens and manage your own sign-in
     *
     * @see docs/design.md SEC-21, API-18, SEC-59
     */
    case MembersSignInOwn = 'members.signIn.own';

    /**
     * Change another person's sign-in address, after checking a photo ID.
     *
     * @summary Change another person's sign-in address
     *
     * @see docs/design.md MEM-21, PRM-2
     */
    case MembersSignInAddressChangeForAnother = 'members.signInAddress.changeForAnother';

    /**
     * Reset a person's second factor.
     *
     * @summary Reset a person's second factor
     *
     * @see docs/design.md SEC-61, PRM-2
     */
    case MembersSecondFactorReset = 'members.secondFactor.reset';

    /**
     * Read a person's sign-in sessions and personal tokens, never a token itself, end any of them and revoke
     * any token: a person their own, and a role that carries it, apart from the levels, for anyone.
     *
     * @summary End any person's sign-in sessions and personal tokens
     *
     * @see docs/design.md API-18, SEC-21, PRM-15
     */
    case MembersSignInRevoke = 'members.signIn.revoke';

    /**
     * Create a plan, and change a plan and its price.
     *
     * @summary Create and edit plans and their prices
     *
     * @see docs/design.md MEM-3, PRM-2
     */
    case MoneyPlanManage = 'money.plan.manage';

    /**
     * Read the catalogue of notifications.
     *
     * @summary View the list of notifications
     *
     * @see docs/design.md NTF-1
     */
    case MessagesNotificationView = 'messages.notification.view';

    /**
     * Edit a notification's wording and the shared places it is sent to, preview it and send oneself a test.
     *
     * @summary Edit the wording of notifications and test them
     *
     * @see docs/design.md NTF-1, SLK-5
     */
    case MessagesNotificationManage = 'messages.notification.manage';

    /**
     * Read the record of the messages sent to a person.
     *
     * @summary View the messages sent to a person
     *
     * @see docs/design.md MSG-8
     */
    case MessagesRecordView = 'messages.record.view';

    /**
     * Link a person to their account at a chat service manually, or unlink it.
     *
     * @summary Link or unlink a person's chat account
     *
     * @see docs/design.md SLK-2
     */
    case MessagesChatAccountTie = 'messages.chatAccount.tie';

    /**
     * Export personal data, by any path. No action asks for it alone. It is needed to mark a webhook as
     * carrying personal data, and to create an API key that reads personal data.
     *
     * @summary Export personal data
     *
     * @see docs/design.md REP-7, PRM-2, INT-8, PRM-12
     */
    case ReportsPersonalDataExport = 'reports.personalData.export';

    /**
     * The global admin permission. Give, change or end a person's role, and create, change or delete a role and
     * what it may do.
     *
     * @summary Manage roles and who holds them
     *
     * @see docs/design.md PRM-7, D141
     */
    case SystemGlobalAdmin = 'system.globalAdmin';

    /**
     * Read the roles, who has each, and what a person may do and which role gives it.
     *
     * @summary View the roles and who holds each
     *
     * @see docs/design.md PRM-8
     */
    case SystemRoleView = 'system.role.view';

    /**
     * Read the registered clients.
     *
     * @summary View the registered apps
     *
     * @see docs/design.md API-14
     */
    case SystemClientView = 'system.client.view';

    /**
     * Register, change or remove a client.
     *
     * @summary Register, edit or remove an app
     *
     * @see docs/design.md API-14
     */
    case SystemClientManage = 'system.client.manage';

    /**
     * Read the API keys and the health of each.
     *
     * @summary View the API keys and their health
     *
     * @see docs/design.md INT-14
     */
    case SystemIntegrationKeyView = 'system.integrationKey.view';

    /**
     * Create, change, replace or revoke an API key.
     *
     * @summary Create, edit, replace or revoke an API key
     *
     * @see docs/design.md API-22, PRM-12
     */
    case SystemIntegrationKeyManage = 'system.integrationKey.manage';

    /**
     * Read the installed plugins and their recent errors.
     *
     * @summary View the installed plugins and their errors
     *
     * @see docs/design.md ADM-4
     */
    case SystemPluginView = 'system.plugin.view';

    /**
     * Open the list of plugins and a plugin's page. It shows nothing by itself: each section of the page needs
     * its own permission as well, and a plugin of which the person may see no section is not found.
     *
     * @summary Open the list of plugins and a plugin's page
     *
     * @see docs/design.md INT-6, R575
     */
    case SystemPluginPageView = 'system.pluginPage.view';

    /**
     * Change a plugin's state and run its test.
     *
     * @summary Turn a plugin on or off and test it
     *
     * @see docs/design.md INT-15, SEC-25
     */
    case SystemPluginManage = 'system.plugin.manage';

    /**
     * Change a plugin's keys and settings.
     *
     * @summary Edit a plugin's keys and settings
     *
     * @see docs/design.md INT-6, PRM-2
     */
    case SystemPluginChangeKeys = 'system.plugin.changeKeys';

    /**
     * Read the outgoing webhook subscriptions.
     *
     * @summary View the outgoing webhook subscriptions
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookSubscriptionView = 'system.webhookSubscription.view';

    /**
     * Add, change or remove an outgoing webhook subscription.
     *
     * @summary Add, edit or remove an outgoing webhook subscription
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookSubscriptionManage = 'system.webhookSubscription.manage';

    /**
     * Read the delivery log of outgoing webhooks.
     *
     * @summary View the delivery log of outgoing webhooks
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookDeliveryView = 'system.webhookDelivery.view';

    /**
     * Resend an outgoing webhook delivery.
     *
     * @summary Resend an outgoing webhook
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookDeliveryReplay = 'system.webhookDelivery.replay';

    /**
     * Read the log of incoming webhooks, stored messages included.
     *
     * @summary View the log of incoming webhooks
     *
     * @see docs/design.md INT-9
     */
    case SystemIncomingWebhookView = 'system.incomingWebhook.view';

    /**
     * Retry a stored incoming webhook, or give up one that failed.
     *
     * @summary Retry or give up a failed incoming webhook
     *
     * @see docs/design.md OPS-13, R213
     */
    case SystemIncomingWebhookReplay = 'system.incomingWebhook.replay';

    /**
     * Read the scheduled jobs, their runs and the job queue.
     *
     * @summary View the scheduled jobs and the job queue
     *
     * @see docs/design.md OPS-4, OPS-12
     */
    case SystemJobView = 'system.job.view';

    /**
     * Schedule a job, or remove one a person scheduled.
     *
     * @summary Schedule a job or remove one
     *
     * @see docs/design.md OPS-12
     */
    case SystemJobSchedule = 'system.job.schedule';

    /**
     * Try a failed item of the job queue again.
     *
     * @summary Retry a failed job
     */
    case SystemJobRetry = 'system.job.retry';

    /**
     * Read the audit trail.
     *
     * @summary View the audit trail
     *
     * @see docs/design.md AUD-7
     */
    case SystemAuditView = 'system.audit.view';

    /**
     * Search the logs.
     *
     * @summary Search the system logs
     *
     * @see docs/design.md LOG-4
     */
    case SystemLogView = 'system.log.view';

    /**
     * See the last successful backup and the last tested restore, and whether the backup is out of date.
     *
     * @summary See the status of the backups
     *
     * @see docs/design.md OPS-36
     */
    case SystemBackupView = 'system.backup.view';

    /**
     * See what is being limited, and the blocked addresses.
     *
     * @summary See the rate limits and blocked addresses
     *
     * @see docs/design.md SEC-7
     */
    case SystemRateLimitView = 'system.rateLimit.view';

    /**
     * Block an address or a range, or unblock it.
     *
     * @summary Block or unblock a network address
     *
     * @see docs/design.md SEC-7, SEC-29
     */
    case SystemAddressBlock = 'system.address.block';

    /**
     * Read the system settings. A secret shows only whether it is set.
     *
     * @summary View the system settings
     *
     * @see docs/design.md SEC-4
     */
    case SystemSettingView = 'system.setting.view';

    /**
     * Change a system setting.
     *
     * @summary Edit the system settings
     *
     * @see docs/design.md OPS-16, PRM-14
     */
    case SystemSettingManage = 'system.setting.manage';

    /**
     * Read the import runs and their comparisons.
     *
     * @summary View the import runs and their comparisons
     *
     * @see docs/design.md MIG-3
     */
    case SystemImportView = 'system.import.view';

    /**
     * Start an import run.
     *
     * @summary Start an import run
     *
     * @see docs/design.md MIG-2, MIG-3
     */
    case SystemImportRun = 'system.import.run';

    /**
     * See the queues given to a role the person has, take an item and add a note.
     *
     * @summary Work the queues of your roles
     *
     * @see docs/design.md QUE-1, QUE-2
     */
    case SystemQueueWork = 'system.queue.work';

    /**
     * Set which roles a queue is given to and where it posts.
     *
     * @summary Set who works each queue and where it posts
     *
     * @see docs/design.md QUE-3, QUE-4
     */
    case SystemQueueManage = 'system.queue.manage';

    /**
     * State the address of the person a call is made for. It is the one permission a frontend's API key has. No
     * action asks for it: the server checks it on each call that states an address.
     *
     * @summary Pass on the network address of a signed-in person
     *
     * @see docs/design.md API-17, SEC-54
     */
    case SystemCallerAddressState = 'system.callerAddress.state';

    // The agreements part.

    /**
     * Read the agreements a person has signed and which of them are current.
     *
     * @summary View a person's signed agreements
     *
     * @see docs/design.md AGR-2, AGR-3
     */
    case MembersAgreementView = 'members.agreement.view';

    /**
     * Sign an agreement for oneself, or for a child as their guardian.
     *
     * @summary Sign an agreement for yourself or your child
     *
     * @see docs/design.md AGR-2, AGR-8
     */
    case MembersAgreementSign = 'members.agreement.sign';

    /**
     * Write an agreement, publish a new version of it and say who must sign it.
     *
     * @summary Write and publish agreements
     *
     * @see docs/design.md AGR-1, MEM-12
     */
    case MembersAgreementManage = 'members.agreement.manage';

    /**
     * Record an agreement a person signed on paper against them, with its scan.
     *
     * @summary Record an agreement signed on paper
     *
     * @see docs/design.md AGR-2, AGR-7
     */
    case MembersAgreementRecordPaper = 'members.agreement.recordPaper';

    // The membership changes part.

    /**
     * Change a membership's plan or cancel it.
     *
     * @summary Change or cancel a person's membership
     *
     * @see docs/design.md MEM-7, MEM-9
     */
    case MembersMembershipChange = 'members.membership.change';

    /**
     * Add a person to a household's membership, or take one off.
     *
     * @summary Add or remove people in a household
     *
     * @see docs/design.md MEM-2
     */
    case MembersHouseholdManage = 'members.household.manage';

    /**
     * Read an invitation to take a place on a plan, and accept or decline it, from the link sent to the address
     * invited.
     *
     * @summary Accept or decline an invitation to a plan
     *
     * @see docs/design.md MEM-2, D271
     */
    case MembersMembershipInvitationRespond = 'members.membershipInvitation.respond';

    // The joining part.

    /**
     * Join as oneself while signed in, or on a screen handed over to one.
     *
     * @summary Join as a member
     *
     * @see docs/design.md MEM-4
     */
    case MembersJoiningOwn = 'members.joining.own';

    /**
     * Approve or turn down a joining on a plan that needs approval.
     *
     * @summary Approve or decline a person joining a plan
     *
     * @see docs/design.md MEM-4
     */
    case MembersJoiningApprove = 'members.joining.approve';

    // The hand-overs part.

    /**
     * Start a hand-over, in which a person fills in their own forms on an admin's screen.
     *
     * @summary Hand your screen to a person to fill in their forms
     *
     * @see docs/design.md ADM-10, SEC-33
     */
    case MembersHandOverStart = 'members.handOver.start';

    /**
     * Fill in one's own forms in a hand-over.
     *
     * @summary Fill in your own forms on an admin's screen
     *
     * @see docs/design.md ADM-10, SEC-33
     */
    case MembersHandOverUse = 'members.handOver.use';

    // The single-purpose links part.

    /**
     * End the token of the single-purpose link one has opened, and its session, whether or not the link names a
     * person.
     *
     * @summary Close a one-time link you opened
     *
     * @see docs/design.md API-19, SEC-32
     */
    case MembersLinkTokenEnd = 'members.linkToken.end';

    // The directory part.

    /**
     * Define the fields a member may fill in on their profile and their directory entry.
     *
     * @summary Define the fields of profiles and the directory
     *
     * @see docs/design.md POR-9, DIR-1
     */
    case MembersProfileFieldManage = 'members.profileField.manage';

    /**
     * Choose whether one is in the directory and what it shows of one.
     *
     * @summary Choose what the directory shows of you
     *
     * @see docs/design.md DIR-1
     */
    case MembersDirectoryOwn = 'members.directory.own';

    /**
     * Search the member directory. Every person in good standing or in their grace period has it, and no API
     * key does.
     *
     * @summary Search the member directory
     *
     * @see docs/design.md DIR-2
     */
    case MembersDirectorySearch = 'members.directory.search';

    /**
     * Keep a person's private photo, taken by the organization in person, in place of the one before. Apart. Nothing
     * removes one. A role or a certification gives it by name.
     *
     * @summary Set a person's private photo
     *
     * @see docs/design.md MEM-13, MEM-18
     */
    case MembersPrivatePhotoSet = 'members.privatePhoto.set';

    /**
     * Set a student's fields that their course lists: the fields of a person a course lets its instructors
     * set for its students. Apart. Held only within a course, where it reaches the holder's students
     * through that course and the fields that course lists; held anywhere else, it gives nothing.
     *
     * @summary Edit your students' details for your course
     *
     * @see docs/design.md EVT-1, MEM-13, PRM-5
     */
    case MembersCourseFieldSet = 'members.courseField.set';

    // The app data part.

    /**
     * Read and change what an app keeps about oneself, such as that one took a guided tour: through an app,
     * that app's own; with a personal token, any app's. Only one's own: no role gives it, and no key holds it.
     *
     * @summary Read and change what an app keeps about you
     *
     * @see docs/design.md API-27
     */
    case MembersAppDataOwn = 'members.appData.own';

    // The services part.

    /**
     * Read a person's holdings of extra services.
     *
     * @summary View a person's recurring items
     *
     * @see docs/design.md SVC-2, SVC-12
     */
    case MembersRecurringItemView = 'members.recurringItem.view';

    /**
     * List and search the holdings of extra services.
     *
     * @summary List and search everyone's recurring items
     *
     * @see docs/design.md SVC-7
     */
    case MembersRecurringItemList = 'members.recurringItem.list';

    /**
     * Take an extra service, or keep an included unit by paying for it.
     *
     * @summary Take an item from the Store
     *
     * @see docs/design.md SVC-2, SVC-11
     */
    case MembersRecurringItemTake = 'members.recurringItem.take';

    /**
     * Assign a unit of an extra service to a person, end a holding or move it.
     *
     * @summary Assign, move or end a person's Store item
     *
     * @see docs/design.md SVC-8, SVC-12
     */
    case MembersRecurringItemAssign = 'members.recurringItem.assign';

    /**
     * Read the units of the extra services and who has each.
     *
     * @summary View the item units and who has each
     *
     * @see docs/design.md SVC-12
     */
    case MembersItemUnitView = 'members.itemUnit.view';

    /**
     * Add, change or retire a unit of an extra service.
     *
     * @summary Add, edit or retire item units
     *
     * @see docs/design.md SVC-1
     */
    case MembersItemUnitManage = 'members.itemUnit.manage';

    /**
     * Join the waitlist of an extra service: for oneself, or for the person one pays for.
     *
     * @summary Join the waitlist for a Store item
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistJoin = 'members.itemWaitlist.join';

    /**
     * Read the entries on the waitlists of extra services: one's own, those of the person one pays for and
     * of one's household, or any for a role that sees people's accounts.
     *
     * @summary View anyone's places on Store waitlists
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistView = 'members.itemWaitlist.view';

    /**
     * Leave the waitlist of an extra service, which declines a unit offered: one's own, that of the person
     * one pays for, or any for a role that edits people's records.
     *
     * @summary Remove anyone from a Store item's waitlist
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistLeave = 'members.itemWaitlist.leave';

    /**
     * Define an extra service and its price, change it or retire it.
     *
     * @summary Create, edit or retire Store items and their prices
     *
     * @see docs/design.md SVC-1
     */
    case MoneyItemManage = 'money.item.manage';

    // The ledger part.

    /**
     * List and search the invoices.
     *
     * @summary List and search invoices
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceList = 'money.invoice.list';

    /**
     * Read an invoice and its lines.
     *
     * @summary View an invoice and its lines
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceView = 'money.invoice.view';

    /**
     * Create an invoice manually.
     *
     * @summary Create an invoice by hand
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceRaise = 'money.invoice.raise';

    /**
     * Void or waive a line of an invoice, by a new row that names it.
     *
     * @summary Void or waive an invoice line
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceAdjust = 'money.invoice.adjust';

    /**
     * Pay an invoice with a saved method, one's own, or a member's after creating it.
     *
     * @summary Pay an invoice with a saved payment method
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoicePay = 'money.invoice.pay';

    /**
     * List and search the payments.
     *
     * @summary List and search payments
     *
     * @see docs/design.md PAY-5
     */
    case MoneyPaymentList = 'money.payment.list';

    /**
     * Read a payment and what it paid.
     *
     * @summary View a payment and what it paid
     *
     * @see docs/design.md PAY-5
     */
    case MoneyPaymentView = 'money.payment.view';

    /**
     * Record a payment made outside the system, by cash or check.
     *
     * @summary Record a cash or check payment
     *
     * @see docs/design.md PAY-12
     */
    case MoneyPaymentRecordOutside = 'money.payment.recordOutside';

    /**
     * Pay a payer's credit back to them.
     *
     * @summary Pay out a payer's credit
     *
     * @see docs/design.md PAY-5
     */
    case MoneyCreditPayOut = 'money.credit.payOut';

    // The payments part.

    /**
     * Read a payer's saved method, by its hints.
     *
     * @summary View a payer's saved payment method
     *
     * @see docs/design.md PAY-3
     */
    case MoneyPaymentMethodView = 'money.paymentMethod.view';

    /**
     * Save a payment method, replace it or remove it.
     *
     * @summary Save, replace or remove a payment method
     *
     * @see docs/design.md PAY-3, PAY-46
     */
    case MoneyPaymentMethodChange = 'money.paymentMethod.change';

    /**
     * Settle manually a charge that could not be settled, as the payment company's own records show it.
     *
     * @summary Settle a stuck charge by hand
     *
     * @see docs/design.md PAY-16
     */
    case MoneyChargeSettleByHand = 'money.charge.settleByHand';

    // The billing part.

    /**
     * Read a payer's account: what is billed, when, and what is owed.
     *
     * @summary View a payer's billing and what is owed
     *
     * @see docs/design.md PAY-32
     */
    case MoneyAccountView = 'money.account.view';

    /**
     * Read the billing runs and what each charged.
     *
     * @summary View the billing runs and what each charged
     *
     * @see docs/design.md PAY-33
     */
    case MoneyBillingView = 'money.billing.view';

    /**
     * Run the billing of one account now.
     *
     * @summary Run a payer's billing now
     *
     * @see docs/design.md PAY-33
     */
    case MoneyBillingRun = 'money.billing.run';

    // The recovery part.

    /**
     * List the cases of failed payments.
     *
     * @summary List the recovery cases of failed payments
     *
     * @see docs/design.md PAY-22
     */
    case MoneyRecoveryList = 'money.recovery.list';

    /**
     * Read a case of a failed payment and its status.
     *
     * @summary View a recovery case and its status
     *
     * @see docs/design.md PAY-22
     */
    case MoneyRecoveryView = 'money.recovery.view';

    /**
     * Work a case of a failed payment: note it, try the charge again, extend its grace period.
     *
     * @summary Note, retry or extend a recovery case
     *
     * @see docs/design.md PAY-26
     */
    case MoneyRecoveryWork = 'money.recovery.work';

    /**
     * Close a case of a failed payment, and change the steps of the sequence.
     *
     * @summary Close recovery cases and edit their steps
     *
     * @see docs/design.md PAY-23
     */
    case MoneyRecoveryManage = 'money.recovery.manage';

    // The payment reports part.

    /**
     * Refund a payment, in whole or in part.
     *
     * @summary Refund a payment
     *
     * @see docs/design.md PAY-10, PRM-14
     */
    case MoneyPaymentRefund = 'money.payment.refund';

    /**
     * Read the disputes a payment company reported.
     *
     * @summary View payment disputes
     *
     * @see docs/design.md PAY-11
     */
    case MoneyDisputeView = 'money.dispute.view';

    /**
     * Answer a dispute and note it.
     *
     * @summary Answer and note a payment dispute
     *
     * @see docs/design.md PAY-11
     */
    case MoneyDisputeWork = 'money.dispute.work';

    // The pricing part.

    /**
     * Read the tax table: each tax, its rate and what it applies to.
     *
     * @summary View the tax table
     *
     * @see docs/design.md PAY-66
     */
    case MoneyTaxTableView = 'money.taxTable.view';

    /**
     * Add a tax or a rate to the tax table, or say what it applies to.
     *
     * @summary Edit the tax table
     *
     * @see docs/design.md PAY-66
     */
    case MoneyTaxTableManage = 'money.taxTable.manage';

    /**
     * Read the discount codes and their uses.
     *
     * @summary View the discount codes and their uses
     *
     * @see docs/design.md PAY-17
     */
    case MoneyDiscountCodeView = 'money.discountCode.view';

    /**
     * Create a discount code, change its limits and its expiration.
     *
     * @summary Create and edit discount codes
     *
     * @see docs/design.md PAY-17
     */
    case MoneyDiscountCodeManage = 'money.discountCode.manage';

    // The donations part.

    /**
     * List and search the donations.
     *
     * @summary List and search donations
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationList = 'money.donation.list';

    /**
     * Read a donation, a recurring one included.
     *
     * @summary View a donation
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationView = 'money.donation.view';

    /**
     * Stop one's own recurring donation.
     *
     * @summary Stop your own recurring donation
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationStop = 'money.donation.stop';

    // The legacy subscriptions part.

    /**
     * Read a legacy subscription a payment company runs for a member.
     *
     * @summary View a legacy subscription
     *
     * @see docs/design.md PAY-52
     */
    case MoneyLegacySubscriptionView = 'money.legacySubscription.view';

    /**
     * Link a legacy subscription to its member, or end it.
     *
     * @summary Link or end a legacy subscription
     *
     * @see docs/design.md PAY-52, PAY-58
     */
    case MoneyLegacySubscriptionManage = 'money.legacySubscription.manage';

    /**
     * Read the payments that arrived for no member on record.
     *
     * @summary View payments that match no member
     *
     * @see docs/design.md PAY-54
     */
    case MoneyHeldPaymentView = 'money.heldPayment.view';

    /**
     * Give a payment that arrived for no member to the member it was for. Refunding such a payment instead
     * needs the permission to refund a payment.
     *
     * @summary Give an unmatched payment to its member
     *
     * @see docs/design.md PAY-54, PRM-14
     */
    case MoneyHeldPaymentAssign = 'money.heldPayment.assign';

    // The read-in part.

    /**
     * Read the sales a register or a payment company charged outside the system.
     *
     * @summary View sales charged outside the system
     *
     * @see docs/design.md PAY-61
     */
    case MoneyOutsideSaleView = 'money.outsideSale.view';

    /**
     * Read how what the payment companies report agrees with the ledger.
     *
     * @summary View the reconciliation with payment companies
     *
     * @see docs/design.md PAY-14
     */
    case MoneyReconciliationView = 'money.reconciliation.view';

    /**
     * Read a payment company's reports now, and settle a difference.
     *
     * @summary Run a reconciliation and settle differences
     *
     * @see docs/design.md PAY-14
     */
    case MoneyReconciliationRun = 'money.reconciliation.run';

    /**
     * Export the ledger as a plain file for the books.
     *
     * @summary Export the ledger for the books
     *
     * @see docs/design.md PAY-15
     */
    case MoneyAccountingExport = 'money.accounting.export';

    // The billing switch part.

    /**
     * Read shadow billing, the matching of saved cards and which memberships are switched.
     *
     * @summary View the billing switch and shadow billing
     *
     * @see docs/design.md MIG-15, MIG-13
     */
    case MoneySwitchView = 'money.switch.view';

    /**
     * Switch a membership's biller, or hand it back, and switch storage the store billed to this system.
     *
     * @summary Switch a membership's billing to this system
     *
     * @see docs/design.md MIG-14, MIG-16, MIG-28
     */
    case MoneySwitchManage = 'money.switch.manage';

    // The notifications part.

    /**
     * Read a person's choices of how they are told what.
     *
     * @summary View a person's notification choices
     *
     * @see docs/design.md NTF-3
     */
    case MessagesPreferenceView = 'messages.preference.view';

    /**
     * Change one's own choices of how one is told what.
     *
     * @summary Change your own notification choices
     *
     * @see docs/design.md NTF-3
     */
    case MessagesPreferenceChange = 'messages.preference.change';

    /**
     * Give one's consent to be sent texts.
     *
     * @summary Agree to be sent texts
     *
     * @see docs/design.md MSG-9
     */
    case MessagesTextConsentGive = 'messages.textConsent.give';

    /**
     * Withdraw a person's consent to be sent texts, one's own or, at a person's word, theirs.
     *
     * @summary Withdraw a person's consent to texts
     *
     * @see docs/design.md MSG-9
     */
    case MessagesTextConsentWithdraw = 'messages.textConsent.withdraw';

    // The mailing lists part.

    /**
     * Subscribe to a mailing list, or unsubscribe from one.
     *
     * @summary Subscribe to or unsubscribe from mailing lists
     *
     * @see docs/design.md MSG-5
     */
    case MessagesSubscriptionOwn = 'messages.subscription.own';

    /**
     * Read the mailing lists.
     *
     * @summary View the mailing lists
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListView = 'messages.list.view';

    /**
     * Read who is on a mailing list.
     *
     * @summary See who is on a mailing list
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListViewMembers = 'messages.list.viewMembers';

    /**
     * Create, change or retire a mailing list.
     *
     * @summary Create, edit or retire a mailing list
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListManage = 'messages.list.manage';

    // The blasts part.

    /**
     * Read the blasts, written and sent.
     *
     * @summary View the blasts, drafts and sent
     *
     * @see docs/design.md MSG-4
     */
    case MessagesBlastView = 'messages.blast.view';

    /**
     * Write a blast, preview it and send it to oneself as a test.
     *
     * @summary Write and test a blast
     *
     * @see docs/design.md MSG-4
     */
    case MessagesBlastWrite = 'messages.blast.write';

    /**
     * Send a blast. A role's holding of it can be limited to one mailing list.
     *
     * @summary Send a blast to a mailing list
     *
     * @see docs/design.md MSG-4, MSG-7, PRM-5
     */
    case MessagesBlastSend = 'messages.blast.send';

    // The channels part.

    /**
     * Read the automatic channels and who is in each.
     *
     * @summary View the automatic chat channels and their members
     *
     * @see docs/design.md SLK-4
     */
    case MessagesChannelView = 'messages.channel.view';

    /**
     * Create, change or retire an automatic channel.
     *
     * @summary Create, edit or retire an automatic chat channel
     *
     * @see docs/design.md SLK-4
     */
    case MessagesChannelManage = 'messages.channel.manage';

    // The pages part.

    /**
     * Read a document created for an audience one is in.
     *
     * @summary Read the documents meant for you
     *
     * @see docs/design.md CNT-1, CNT-2
     */
    case MessagesDocumentRead = 'messages.document.read';

    /**
     * Read every document, whatever its audience.
     *
     * @summary Read every document, whatever its audience
     *
     * @see docs/design.md CNT-1
     */
    case MessagesDocumentViewAll = 'messages.document.viewAll';

    /**
     * Write a document, give it its audience and its files, and retire it.
     *
     * @summary Write, publish and retire documents
     *
     * @see docs/design.md CNT-1, CNT-4
     */
    case MessagesDocumentManage = 'messages.document.manage';

    // The reports part.

    /**
     * Run a report of the catalogue.
     *
     * @summary Run reports
     *
     * @see docs/design.md REP-4
     */
    case ReportsReportRun = 'reports.report.run';

    /**
     * Keep one's own saved views of a report.
     *
     * @summary Save your own views of a report
     *
     * @see docs/design.md REP-3
     */
    case ReportsSavedViewOwn = 'reports.savedView.own';

    /**
     * Schedule a report to be sent, and stop a schedule.
     *
     * @summary Schedule reports to be sent
     *
     * @see docs/design.md REP-5
     */
    case ReportsScheduleManage = 'reports.schedule.manage';

    /**
     * Read the numbers to watch, each one count with its written definition. A number is shown only to a person
     * who may read everything it counts.
     *
     * @summary View the numbers to watch
     *
     * @see docs/design.md REP-1, REP-6
     */
    case ReportsMetricView = 'reports.metric.view';

    // The checkout guard part.

    /**
     * Read the status of the checkout guard: attempts counted, and whether checkout is paused.
     *
     * @summary See the checkout guard's status
     *
     * @see docs/design.md SEC-12
     */
    case SystemCheckoutView = 'system.checkout.view';

    /**
     * Pause or restart checkout, and set when a challenge is asked.
     *
     * @summary Pause or restart checkout
     *
     * @see docs/design.md SEC-12, SEC-15
     */
    case SystemCheckoutManage = 'system.checkout.manage';

    // Signing in on a frontend.

    /**
     * Pass on what a person typed to sign in, to give a reauthentication or to change how they sign in, to the
     * actions only the organization's own frontend may call. It marks a frontend's API key, which has it beside
     * the permission to state the caller's address and names the one client it serves. No action asks for it of
     * a person: the server checks it on the API key alone, and a person has it only so as to give it to an API
     * key.
     *
     * @summary Pass sign-ins on for a first-party frontend
     *
     * @see docs/design.md API-13, API-17, SEC-54
     */
    case SystemSignInPass = 'system.signIn.pass';

    // The access part.

    /**
     * Make the access check: whether the person who showed a code, or a person named at a tool or an area,
     * may go in now, acted on or only asked. It is the one permission a reader's API key needs, and one an
     * API key may have, and asking has no permission of its own. It is not marked as reading personal data,
     * since an answer names only the holder of the code shown or a person the caller may see, by a short
     * name, and every check is recorded.
     *
     * @summary Make the access check
     *
     * @see docs/design.md ACC-8, ACC-14, PRM-14
     */
    case AccessCheckStart = 'access.check.start';

    // The badges part.

    /**
     * Enroll a phone for one's own badge (ACC-26, PRM-14). A person's own alone, from a sign-in session:
     * no role gives it, no key holds it, and no link or hand-over reaches it. A personal token enrolls for
     * its own person, as its person may (API-18).
     *
     * @summary Enroll your phone for your badge
     */
    case AccessBadgeEnrollmentEnroll = 'access.badgeEnrollment.enroll';

    /**
     * List a person's phones enrolled for the badge, the revoked ones included, but never a key (POR-5).
     *
     * @summary View a person's phones enrolled for the badge
     */
    case AccessBadgeEnrollmentView = 'access.badgeEnrollment.view';

    /**
     * Revoke a phone enrolled for a person's badge (ACC-18, ACC-28, POR-5): a person their own, and a role
     * that carries it, apart from the levels, for anyone. It goes with unbinding a card, which the
     * membership role does for anyone (ACC-18, PRM-3).
     *
     * @summary Revoke any person's badge phone
     */
    case AccessBadgeEnrollmentRevoke = 'access.badgeEnrollment.revoke';

    // The access cards part.

    /**
     * List a person's access cards, the unassigned ones included, but never a card's number: a person
     * their own, and a role for anyone.
     *
     * @summary View a person's access cards
     *
     * @see docs/design.md ACC-6, ACC-18
     */
    case AccessAccessCardView = 'access.accessCard.view';

    /**
     * Assign an access card to a person, and replace one in the same step. It stands apart from the levels.
     *
     * @summary Assign an access card to a person
     *
     * @see docs/design.md ACC-6, ACC-18, PRM-3, PRM-14
     */
    case AccessAccessCardAssign = 'access.accessCard.assign';

    /**
     * Unassign an access card: a person their own lost card, and a role for anyone. It stands apart from
     * the levels.
     *
     * @summary Unassign a person's access card
     *
     * @see docs/design.md ACC-6, ACC-18, PRM-14
     */
    case AccessAccessCardUnassign = 'access.accessCard.unassign';

    // The hardware part.

    /**
     * See the hardware the organization has attached or placed, with each piece's heartbeat.
     *
     * @summary View the hardware and its heartbeat
     *
     * @see docs/design.md D38
     */
    case AccessHardwareView = 'access.hardware.view';

    /**
     * Add hardware, change it and retire it, set what it shows and its demonstration, and tie a key to it to set it up.
     *
     * @summary Add, set up, edit or retire hardware
     *
     * @see docs/design.md D38, R586, PRM-14
     */
    case AccessHardwareManage = 'access.hardware.manage';

    // The tools and areas part.

    /**
     * See the tools that access is controlled to, with whether each is in service, what each requires and
     * what it would take the caller to use it, and the hardware located there. A member in good standing
     * holds it.
     *
     * @summary See the tools and what each needs
     *
     * @see docs/design.md ACC-29, ACC-12, CERT-10
     */
    case AccessToolView = 'access.tool.view';

    /**
     * Add, change and retire a tool.
     *
     * @summary Add, edit or retire a tool
     *
     * @see docs/design.md ACC-29
     */
    case AccessToolManage = 'access.tool.manage';

    /**
     * See the areas that access is controlled to, with whether each is in service and the hardware located
     * there.
     *
     * @summary See the areas and whether each is in service
     *
     * @see docs/design.md ACC-29, ACC-12
     */
    case AccessAreaView = 'access.area.view';

    /**
     * Add, change, move inside another area and retire an area.
     *
     * @summary Add, edit, move or retire an area
     *
     * @see docs/design.md ACC-29, D285
     */
    case AccessAreaManage = 'access.area.manage';

    /**
     * Take a tool or an area out of service with a reason, and return it to service.
     *
     * @summary Take a tool or area out of service
     *
     * @see docs/design.md ACC-12, R598
     */
    case AccessOutOfServiceMark = 'access.outOfService.mark';
    // The events part.

    /**
     * Add, rename and retire the organization's own categories of event.
     *
     * @summary Add, rename or retire event categories
     *
     * @see docs/design.md EVT-29
     */
    case EventsCategoryManage = 'events.category.manage';

    /**
     * Read the courses, the reusable definitions of classes, with their defaults and age lines. A person
     * signed in has it for each course they can come to.
     *
     * @summary View the courses
     *
     * @see docs/design.md EVT-1, AGE-4, EVT-17
     */
    case EventsCourseView = 'events.course.view';

    /**
     * Add, change and retire a course, with its default prices, duration, seats and age lines.
     *
     * @summary Create, edit or retire a course
     *
     * @see docs/design.md EVT-1, AGE-4, PRM-13
     */
    case EventsCourseManage = 'events.course.manage';

    /**
     * Read the list of a course's instructors, the people who hold the certification it names for its
     * teachers. No relationship gives it: a person who reads a course as one who can come to it does not
     * read who teaches it here.
     *
     * @summary See who teaches each course
     *
     * @see docs/design.md CERT-11, EVT-17
     */
    case EventsCourseInstructorView = 'events.courseInstructor.view';

    /**
     * Mark a person on a course's list of instructors active or not active for it. An instructor marks
     * themselves for a course they teach, while their second factor is live.
     *
     * @summary Mark a course's instructors active or not
     *
     * @see docs/design.md CERT-11, EVT-18
     */
    case EventsCourseInstructorManage = 'events.courseInstructor.manage';

    /**
     * Read the demand for a course: how many people want it, the days and times they asked for, its
     * waiting lists and its last classes, in numbers and never a name. A person on the course's list of
     * instructors reads the numbers of that course.
     *
     * @summary See the demand for a course
     *
     * @see docs/design.md EVT-20, REP-10
     */
    case EventsDemandView = 'events.demand.view';

    /**
     * Read every event as admins see it, drafts and private events included, with an online event's link.
     *
     * @summary View every event, drafts and private ones included
     *
     * @see docs/design.md ADM-1, EVT-26
     */
    case EventsEventViewAll = 'events.event.viewAll';

    /**
     * Schedule, change, publish, move, cancel and repeat an event, and book an area for a private use.
     *
     * @summary Schedule, edit, publish or cancel events
     *
     * @see docs/design.md EVT-1, EVT-8, EVT-15, EVT-25, EVT-26
     */
    case EventsEventManage = 'events.event.manage';

    /**
     * Read a published event created for an audience one is in, as an event for members is for the members. No
     * role gives it: a person in the event's audience has it for that event.
     *
     * @summary View the events published for you
     *
     * @see docs/design.md EVT-2, EVT-12
     */
    case EventsEventRead = 'events.event.read';

    /**
     * Schedule a class of a course one is an instructor of, from the member's side, published at once with
     * oneself as its instructor; and read the courses one may schedule and the areas a class may be held
     * in. No role gives it: an instructor of the course has it for that course, and a person reads their
     * own.
     *
     * @summary Schedule a class of a course you teach
     *
     * @see docs/design.md EVT-11, POR-12, CERT-11
     */
    case EventsClassSchedule = 'events.class.schedule';

    /**
     * Change the text about a general event and its picture, and nothing else of it: not its price, its
     * seats, its refund terms, whether it is private or where it is posted. An instructor of the event holds
     * it for that event alone. A class's text and picture are its course's.
     *
     * @summary Edit an event's text and picture
     *
     * @see docs/design.md EVT-11, EVT-38, PRM-15
     */
    case EventsEventTextEdit = 'events.eventText.edit';

    /**
     * Change a course's description and its picture, and nothing else of it: not its name, its rules, its
     * prices, its seats or its categories. A person on the course's list of instructors holds it for that
     * course alone.
     *
     * @summary Edit a course's description and picture
     *
     * @see docs/design.md EVT-1, EVT-11, EVT-38, POR-12
     */
    case EventsCourseTextEdit = 'events.courseText.edit';

    /**
     * Send a message to the people registered for an event, by email: one blast to the computed list of its
     * registrants. An instructor of the class holds it for that class alone.
     *
     * @summary Email the people registered for an event
     *
     * @see docs/design.md EVT-11, MSG-3, MSG-4, PRM-15
     */
    case EventsRegistrantMessageSend = 'events.registrantMessage.send';

    // The registrations part.

    /**
     * Register oneself, or a child one is the guardian of, for an event. No role gives it.
     *
     * @summary Register yourself or your child for an event
     *
     * @see docs/design.md EVT-3, AGE-6
     */
    case EventsRegistrationRegister = 'events.registration.register';

    /**
     * Read one's own registrations for events, a child's, or those of the others on a family account where
     * one is an adult on it; and every person's, for a role at the view level of events, as the person
     * page's registrations and activity read them.
     *
     * @summary View people's registrations for events
     *
     * @see docs/design.md POR-8, PRM-15, D142, ADM-2
     */
    case EventsRegistrationView = 'events.registration.view';

    /**
     * Cancel a registration for an event: one's own, or a child's, until the event starts; and every
     * registration for a role that manages events, as the events role does.
     *
     * @summary Cancel anyone's registration for an event
     *
     * @see docs/design.md EVT-7
     */
    case EventsRegistrationCancel = 'events.registration.cancel';

    /**
     * Send a new class pass for a registration, in place of a lost one: one's own, or a child's; and every
     * registration for a role that manages events.
     *
     * @summary Send a new class pass for a registration
     *
     * @see docs/design.md EVT-33, R57
     */
    case EventsRegistrationReissuePass = 'events.registration.reissuePass';

    /**
     * List who is registered for an event, with the status of each registration and whether the waiver is
     * signed.
     *
     * @summary See who is registered for an event
     *
     * @see docs/design.md ADM-1
     */
    case EventsRegistrationViewAll = 'events.registration.viewAll';

    /**
     * See an event's roster: who is registered and their attendance. An instructor of the class holds it
     * for that class alone, and is given of each person only what taking attendance needs.
     *
     * @summary View an event's roster and attendance
     *
     * @see docs/design.md EVT-9, EVT-11, PRM-15
     */
    case EventsRosterView = 'events.roster.view';

    /**
     * Register a person for an event as an admin, with a reason, at no charge or with an invoice left to pay.
     *
     * @summary Register another person for an event
     *
     * @see docs/design.md EVT-3
     */
    case EventsRegistrationManage = 'events.registration.manage';

    /**
     * Take attendance at a class: change and remove check-ins, mark late arrivals, no-shows and who
     * completed, and submit attendance. An instructor of the class holds it for that class alone.
     *
     * @summary Take attendance at a class
     *
     * @see docs/design.md EVT-9, EVT-11, PRM-15
     */
    case EventsAttendanceTake = 'events.attendance.take';

    /**
     * Check a person in to a class, find a person registered for it by a typed name, and make a waiver
     * request at check-in. An instructor of the class holds it for that class alone, and a check-in
     * tablet's key for the class it is pointed at.
     *
     * @summary Check people in to a class
     *
     * @see docs/design.md EVT-9, HW-11, AGR-5, PRM-15
     */
    case EventsCheckInMake = 'events.checkIn.make';

    /**
     * Prove the address a registration's confirmation was sent to, by the button in that email. No role gives
     * it: only the token of that one link, for the registration it was issued for.
     *
     * @summary Confirm the email address of a registration
     *
     * @see docs/design.md EVT-4, SEC-32
     */
    case EventsRegistrationConfirmAddress = 'events.registration.confirmAddress';

    /**
     * Read a place on an event's waitlist: one's own, by its link, or every one for a role that manages events.
     *
     * @summary View places on an event's waitlist
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistView = 'events.waitlist.view';

    /**
     * Leave an event's waitlist, which declines a seat offered: one's own, by its link, or any for a role that
     * manages events.
     *
     * @summary Remove a place from an event's waitlist
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistLeave = 'events.waitlist.leave';

    /**
     * Take a seat offered from an event's waitlist: one's own, by its link, or for a role that manages events.
     *
     * @summary Take a seat offered from a waitlist
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistAccept = 'events.waitlist.accept';

    // The calendar feeds part.

    /**
     * Make the secret address of one's own calendar feed, which stops the address before (EVT-14, API-23). A
     * person's own alone: no role gives it and no key holds it.
     *
     * @summary Make the address of your calendar feed
     */
    case EventsCalendarFeedManage = 'events.calendarFeed.manage';

    // The class requests part.

    /**
     * Ask for a course to be scheduled, or suggest a class that does not exist yet: one's own alone.
     *
     * @summary Ask for a class to be scheduled
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestRequest = 'events.classRequest.request';

    /**
     * Read class requests: one's own, or every one for a role that sees events.
     *
     * @summary View class requests
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestView = 'events.classRequest.view';

    /**
     * Change and withdraw class requests: one's own, or any for a role that runs events, which also puts a
     * suggestion under a course and closes a request with a reason.
     *
     * @summary Edit, withdraw or close class requests
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestManage = 'events.classRequest.manage';

    // The teaching offers part.

    /**
     * Offer to teach a course that needs a teacher, or a class of it with no instructor: one's own alone,
     * and only by one of the course's instructors.
     *
     * @summary Offer to teach a course or class
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferOffer = 'events.teachingOffer.offer';

    /**
     * Read offers to teach: one's own, or every one for a role that sees events.
     *
     * @summary View offers to teach
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferView = 'events.teachingOffer.view';

    /**
     * Withdraw one's own offers to teach: no role gives it, only the relationship `own`.
     *
     * @summary Withdraw your own offers to teach
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferManage = 'events.teachingOffer.manage';

    /**
     * Accept or decline an offer to teach, beside what putting the instructor on the class itself asks:
     * given where managing events is.
     *
     * @summary Accept or decline an offer to teach
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferDecide = 'events.teachingOffer.decide';

    // The instructor applications part.

    /**
     * Apply to teach a course that needs more instructors, to be evaluated by an admin: one's own alone.
     *
     * @summary Apply to teach a course
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationApply = 'events.instructorApplication.apply';

    /**
     * Read instructor applications: one's own, or every one for a role that sees events.
     *
     * @summary View instructor applications
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationView = 'events.instructorApplication.view';

    /**
     * Withdraw one's own instructor applications: no role gives it, only the relationship `own`.
     *
     * @summary Withdraw your own instructor applications
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationManage = 'events.instructorApplication.manage';

    /**
     * Accept or decline an instructor application, beside what certifying the person to teach the course
     * itself asks: given where managing events is.
     *
     * @summary Accept or decline an instructor application
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationDecide = 'events.instructorApplication.decide';

    // The class change requests part.

    /**
     * Ask for a class one teaches to be moved or canceled, and withdraw one's own request: no role gives
     * it, only the relationship `instructor` over that one class, while the second factor is live.
     *
     * @summary Ask to move or cancel a class you teach
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestMake = 'events.changeRequest.make';

    /**
     * Read the requests to move or cancel a class: every one, for a role that runs events, and their own
     * for an instructor of the class.
     *
     * @summary View requests to move or cancel a class
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestView = 'events.changeRequest.view';

    /**
     * Approve or decline a request to move or cancel a class, beside what the move or the cancel itself
     * asks: given where managing events is.
     *
     * @summary Approve or decline requests to move or cancel classes
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestDecide = 'events.changeRequest.decide';

    // The no-shows part.

    /**
     * Read the blocks from registering that missed classes call for, each with its person, the no-show that
     * called for it and how it was decided.
     *
     * @summary View blocks from registering after no-shows
     *
     * @see docs/design.md EVT-21
     */
    case EventsRegistrationBlockView = 'events.registrationBlock.view';

    /**
     * Approve, decline or end early a block from registering, and excuse a no-show or clear its excuse:
     * apart from the levels.
     *
     * @summary Decide blocks from registering and excuse no-shows
     *
     * @see docs/design.md EVT-21, PRM-3
     */
    case EventsRegistrationBlockDecide = 'events.registrationBlock.decide';

    /**
     * Appeal one's own no-show, or a child's one is the guardian of, once, while appeals of it are open. No
     * role gives it: the person, a guardian, or the token of the link the no-show's notice carries, for the
     * registration it was issued for.
     *
     * @summary Appeal your own or your child's no-show
     *
     * @see docs/design.md EVT-22, SEC-32
     */
    case EventsRegistrationAppealNoShow = 'events.registration.appealNoShow';

    // The closures part.

    /**
     * Read the closures the board declared, each with its period, its reason, its announcements and who
     * declared and lifted it.
     *
     * @summary View the closures
     *
     * @see docs/design.md EVT-27
     */
    case EventsClosureView = 'events.closure.view';

    /**
     * Declare the organization closed for a period, canceling the events of it the board chooses or asking
     * their instructors to decide, and lift a closure.
     *
     * @summary Declare or lift a closure
     *
     * @see docs/design.md EVT-27, D107
     */
    case EventsClosureDeclare = 'events.closure.declare';
    // The time entries part.

    /**
     * Record when one really started and stopped a meeting of a class one teaches, by Start class and End
     * class: one's own entry alone, through the relationship `instructor` over that one class while the
     * second factor is live, and no role gives it.
     *
     * @summary Record when you start and end your classes
     *
     * @see docs/design.md INS-2, POR-12
     */
    case EventsTimeEntryRecord = 'events.timeEntry.record';

    /**
     * Read when each instructor of a class really started and stopped each meeting: a role that sees
     * events, and the instructors of the class.
     *
     * @summary View when instructors started and ended classes
     *
     * @see docs/design.md INS-2
     */
    case EventsTimeEntryView = 'events.timeEntry.view';

    /**
     * Correct when an instructor started or stopped a meeting, with a reason, at any time: the manage level
     * of money, with a recent reauthentication.
     *
     * @summary Correct an instructor's start or end time
     *
     * @see docs/design.md INS-2
     */
    case MoneyTimeEntryCorrect = 'money.timeEntry.correct';
    // The event walk-ins part.

    /**
     * Make an event walk-in code for an event one teaches, so a person at the door registers and pays on
     * their own phone: through the relationship `instructor` over that one event while the second factor
     * is live, and no role gives it.
     *
     * @summary Make an event walk-in code for your event
     *
     * @see docs/design.md EVT-40
     */
    case EventsWalkInCodeMake = 'events.walkInCode.make';

    // The instructor pay part.

    /**
     * Set or clear how the instructors of a course's classes, or of one class, are paid, and each
     * instructor's share of a class: apart from the levels, which the events role and the treasurer start
     * with.
     *
     * @summary Set how instructors are paid
     *
     * @see docs/design.md INS-3, PRM-2
     */
    case MoneyPayArrangementSet = 'money.payArrangement.set';

    /**
     * Read how the instructors of a course's classes, or of one class, are paid, with each instructor's
     * share of a class, and what instructors earned: a role that sees money, everyone's; a person, their
     * own earnings.
     *
     * @summary View instructor pay and earnings
     *
     * @see docs/design.md INS-3, INS-4
     */
    case MoneyInstructorPayView = 'money.instructorPay.view';

    /**
     * Approve what an instructor earned for a class, or set the figure they are to have for it with a
     * reason: the manage level of money, with a recent reauthentication. The
     * treasurer approves and sets their own as anyone's.
     *
     * @summary Approve or set an instructor's earnings
     *
     * @see docs/design.md INS-5
     */
    case MoneyInstructorPayManage = 'money.instructorPay.manage';

    /**
     * Question a line of what one earned for a class one taught, with a note, which puts it before the
     * treasurer in the queue of instructor pay: one's own line alone, through the relationship `own`, and
     * no role gives it.
     *
     * @summary Question a line of your own earnings
     *
     * @see docs/design.md INS-7
     */
    case MoneyInstructorEarningQuestion = 'money.instructorEarning.question';

    // The search part.

    /**
     * Search across the system for what one may read. It gives no record by itself: each type is searched only
     * for a caller who may list it, and each result is read as that record's own page reads it. A person
     * holds it through the relationship `own`; a role at the view level of the system gives it, so an
     * integration key can be given it and searches the groups its other permissions list.
     *
     * @summary Search across the system
     *
     * @see docs/design.md ADM-13
     */
    case SystemSearchOwn = 'system.search.own';

    /**
     * Read the status of search: whether it is set up and working, and how much each group's index holds.
     *
     * @summary See the status of search
     *
     * @see docs/design.md R602
     */
    case SystemSearchView = 'system.search.view';

    /**
     * Rebuild the search index from the records, for one group or for all.
     *
     * @summary Rebuild the search index
     *
     * @see docs/design.md R602
     */
    case SystemSearchManage = 'system.search.manage';

    // The activity part.

    /**
     * Read a person's activity, one list in time order. Each type of line needs its own permission as well. No
     * relationship gives it, so the list is an admin's.
     *
     * @summary View a person's activity
     *
     * @see docs/design.md ADM-2, R525
     */
    case MembersActivityView = 'members.activity.view';

    /**
     * Read the access record: every scan at a door or a machine, with its answer and the key that asked.
     * Reading it asks a recent reauthentication as well.
     *
     * @summary View the record of every door and tool scan
     *
     * @see docs/design.md ACC-13, SEC-8
     */
    case AccessRecordView = 'access.record.view';

    /**
     * Read who is in the building: everyone with an allowed scan in the building within the setting, each
     * by their short name. It stands apart from the levels, as a permission sensitive by itself, and no
     * relationship gives it. A wall display's key holds it while its screen is who's here (HW-9).
     *
     * @summary See who is in the building
     *
     * @see docs/design.md HW-10, SEC-67
     */
    case AccessPresenceView = 'access.presence.view';

    // The identity checks part.

    /**
     * Record that a person's identity document was looked at in person: its type, by whom and when. Apart:
     * a role or a certification gives it only by name, so it can be given without the members area at edit.
     *
     * @summary Record that you checked a person's ID
     *
     * @see docs/design.md MEM-18
     */
    case MembersIdentityCheckRecord = 'members.identityCheck.record';

    /**
     * List the identity checks recorded for a person, a person their own: each one's type, who checked
     * and when. Apart: a role or a certification gives it only by name.
     *
     * @summary View a person's identity checks
     *
     * @see docs/design.md MEM-18
     */
    case MembersIdentityCheckView = 'members.identityCheck.view';

    // The referrals part.

    /**
     * Get one's referral code and its link, and list the referrals one made. Every person in good standing or
     * in their grace period has it for their own record alone; a role or an integration key that carries it by
     * name has it for every person. Apart: it is in no starting role.
     *
     * @summary Refer new members
     *
     * @see docs/design.md REF-1, REF-4
     */
    case MembersReferralOwn = 'members.referral.own';

    // The certifications part.

    /**
     * See the certifications as an admin defines them: each one's figures, the course that grants it and
     * the one that refreshes it, and the area it is managed from. A holding limited to an area reaches the
     * certifications managed from it and every area inside it; one limited to a course, those that course
     * grants or refreshes.
     *
     * @summary View certifications and their settings
     *
     * @see docs/design.md CERT-1, PRM-5
     */
    case CertificationsCertificationView = 'certifications.certification.view';

    /**
     * Define a certification, change it and delete it. A holding limited to an area reaches the
     * certifications managed from it and every area inside it.
     *
     * @summary Create, edit or delete certifications
     *
     * @see docs/design.md CERT-1, CERT-6, CERT-7
     */
    case CertificationsCertificationManage = 'certifications.certification.manage';

    /**
     * See who holds a certification, where each holding stands and every grant of it. A person sees their
     * own, and an adult of a household those of its people (D142).
     *
     * @summary See who holds a certification
     *
     * @see docs/design.md CERT-6, CERT-10, CERT-13
     */
    case CertificationsHoldingView = 'certifications.holding.view';

    /**
     * Grant a certification by hand, after a one-to-one check, with a note: a first grant, or a renewal
     * where the certification may be renewed by a new grant. It asks a recent reauthentication.
     *
     * @summary Grant a certification by hand
     *
     * @see docs/design.md CERT-4, CERT-7, SEC-59
     */
    case CertificationsHoldingGrant = 'certifications.holding.grant';

    /**
     * Revoke a person's certification at once, with a reason.
     *
     * @summary Revoke a person's certification
     *
     * @see docs/design.md CERT-9
     */
    case CertificationsHoldingRevoke = 'certifications.holding.revoke';

    /**
     * What the permission lets its holder do, in words a person reads (PRM-1): the prose of its case's doc
     * comment, the one place those words are kept. The catalogue's list, a holding's permissions and the
     * warnings before a certification ends all read them here. Empty for a case with no prose.
     */
    public function meaning(): string
    {
        return (new DeclaredTypes)->meaning(new \ReflectionEnumBackedCase(self::class, $this->name)) ?? '';
    }

    /**
     * What the permission lets its holder do, in short words written for a member: the `@summary` line of its
     * case's doc comment, beside its meaning, the one place those words are kept. A holding's permissions and
     * the warnings before a certification ends give it; the catalogue's list gives the whole meaning, written
     * for admins. Empty for a case with no such line.
     */
    public function summary(): string
    {
        $docComment = (string) (new \ReflectionEnumBackedCase(self::class, $this->name))->getDocComment();

        return preg_match('/^\s*\*\s*@summary\s+(.+?)\s*$/m', $docComment, $match) === 1 ? $match[1] : '';
    }

    /**
     * The area the permission belongs to.
     */
    public function area(): Area
    {
        return match ($this) {
            self::MembersPersonList,
            self::MembersPersonView,
            self::MembersPersonViewAge,
            self::MembersPersonCreate,
            self::MembersPersonUpdate,
            self::MembersPersonCorrect,
            self::MembersPersonMerge,
            self::MembersPersonMergeWithSignIn,
            self::MembersPersonSuspend,
            self::MembersPersonRefresh,
            self::MembersGuardianManage,
            self::MembersMembershipList,
            self::MembersMembershipView,
            self::MembersMembershipAssign,
            self::MembersPlanView,
            self::MembersSignInOwn,
            self::MembersSignInAddressChangeForAnother,
            self::MembersSecondFactorReset,
            self::MembersSignInRevoke => Area::Members,
            self::MoneyPlanManage => Area::Money,
            self::MessagesNotificationView,
            self::MessagesNotificationManage,
            self::MessagesRecordView,
            self::MessagesChatAccountTie => Area::Messages,
            self::ReportsPersonalDataExport => Area::Reports,
            self::SystemGlobalAdmin,
            self::SystemRoleView,
            self::SystemClientView,
            self::SystemClientManage,
            self::SystemIntegrationKeyView,
            self::SystemIntegrationKeyManage,
            self::SystemPluginView,
            self::SystemPluginPageView,
            self::SystemPluginManage,
            self::SystemPluginChangeKeys,
            self::SystemWebhookSubscriptionView,
            self::SystemWebhookSubscriptionManage,
            self::SystemWebhookDeliveryView,
            self::SystemWebhookDeliveryReplay,
            self::SystemIncomingWebhookView,
            self::SystemIncomingWebhookReplay,
            self::SystemJobView,
            self::SystemJobSchedule,
            self::SystemJobRetry,
            self::SystemAuditView,
            self::SystemLogView,
            self::SystemBackupView,
            self::SystemRateLimitView,
            self::SystemAddressBlock,
            self::SystemSettingView,
            self::SystemSettingManage,
            self::SystemImportView,
            self::SystemImportRun,
            self::SystemQueueWork,
            self::SystemQueueManage,
            self::SystemCallerAddressState => Area::System,
            // The agreements part.
            self::MembersAgreementView,
            self::MembersAgreementSign,
            self::MembersAgreementManage,
            self::MembersAgreementRecordPaper => Area::Members,
            // The membership changes part.
            self::MembersMembershipChange,
            self::MembersHouseholdManage,
            self::MembersMembershipInvitationRespond => Area::Members,
            // The joining part.
            self::MembersJoiningOwn,
            self::MembersJoiningApprove => Area::Members,
            // The hand-overs part.
            self::MembersHandOverStart,
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => Area::Members,
            // The directory part.
            self::MembersProfileFieldManage,
            self::MembersDirectoryOwn,
            self::MembersDirectorySearch,
            self::MembersPrivatePhotoSet => Area::Members,
            self::MembersCourseFieldSet => Area::Members,
            // The app data part.
            self::MembersAppDataOwn => Area::Members,
            // The services part.
            self::MembersRecurringItemView,
            self::MembersRecurringItemList,
            self::MembersRecurringItemTake,
            self::MembersRecurringItemAssign,
            self::MembersItemUnitView,
            self::MembersItemUnitManage,
            self::MembersItemWaitlistJoin,
            self::MembersItemWaitlistView,
            self::MembersItemWaitlistLeave => Area::Members,
            self::MoneyItemManage => Area::Money,
            // The ledger part.
            self::MoneyInvoiceList,
            self::MoneyInvoiceView,
            self::MoneyInvoiceRaise,
            self::MoneyInvoiceAdjust,
            self::MoneyInvoicePay,
            self::MoneyPaymentList,
            self::MoneyPaymentView,
            self::MoneyPaymentRecordOutside,
            self::MoneyCreditPayOut => Area::Money,
            // The payments part.
            self::MoneyPaymentMethodView,
            self::MoneyPaymentMethodChange,
            self::MoneyChargeSettleByHand => Area::Money,
            // The billing part.
            self::MoneyAccountView,
            self::MoneyBillingView,
            self::MoneyBillingRun => Area::Money,
            // The recovery part.
            self::MoneyRecoveryList,
            self::MoneyRecoveryView,
            self::MoneyRecoveryWork,
            self::MoneyRecoveryManage => Area::Money,
            // The payment reports part.
            self::MoneyPaymentRefund,
            self::MoneyDisputeView,
            self::MoneyDisputeWork => Area::Money,
            // The pricing part.
            self::MoneyTaxTableView,
            self::MoneyTaxTableManage,
            self::MoneyDiscountCodeView,
            self::MoneyDiscountCodeManage => Area::Money,
            // The donations part.
            self::MoneyDonationList,
            self::MoneyDonationView,
            self::MoneyDonationStop => Area::Money,
            // The legacy subscriptions part.
            self::MoneyLegacySubscriptionView,
            self::MoneyLegacySubscriptionManage,
            self::MoneyHeldPaymentView,
            self::MoneyHeldPaymentAssign => Area::Money,
            // The read-in part.
            self::MoneyOutsideSaleView,
            self::MoneyReconciliationView,
            self::MoneyReconciliationRun,
            self::MoneyAccountingExport => Area::Money,
            // The billing switch part.
            self::MoneySwitchView,
            self::MoneySwitchManage => Area::Money,
            // The notifications part.
            self::MessagesPreferenceView,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentGive,
            self::MessagesTextConsentWithdraw => Area::Messages,
            // The mailing lists part.
            self::MessagesSubscriptionOwn,
            self::MessagesListView,
            self::MessagesListViewMembers,
            self::MessagesListManage => Area::Messages,
            // The blasts part.
            self::MessagesBlastView,
            self::MessagesBlastWrite,
            self::MessagesBlastSend => Area::Messages,
            // The channels part.
            self::MessagesChannelView,
            self::MessagesChannelManage => Area::Messages,
            // The pages part.
            self::MessagesDocumentRead,
            self::MessagesDocumentViewAll,
            self::MessagesDocumentManage => Area::Messages,
            // The reports part.
            self::ReportsReportRun,
            self::ReportsSavedViewOwn,
            self::ReportsScheduleManage,
            self::ReportsMetricView => Area::Reports,
            // The checkout guard part.
            self::SystemCheckoutView,
            self::SystemCheckoutManage => Area::System,
            // Signing in on a frontend.
            self::SystemSignInPass => Area::System,
            // The access part.
            self::AccessCheckStart => Area::Access,
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentView,
            self::AccessBadgeEnrollmentRevoke => Area::Access,
            self::AccessAccessCardView,
            self::AccessAccessCardAssign,
            self::AccessAccessCardUnassign => Area::Access,
            // The hardware part.
            self::AccessHardwareView,
            self::AccessHardwareManage => Area::Access,
            // The tools and areas part.
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => Area::Access,
            // The events part.
            self::EventsCategoryManage,
            self::EventsCourseView,
            self::EventsCourseManage,
            self::EventsCourseInstructorView,
            self::EventsCourseInstructorManage,
            self::EventsDemandView,
            self::EventsEventViewAll,
            self::EventsEventManage,
            self::EventsEventRead,
            self::EventsClassSchedule,
            self::EventsEventTextEdit,
            self::EventsCourseTextEdit,
            self::EventsRegistrantMessageSend => Area::Events,
            // The registrations part.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationCancel,
            self::EventsRegistrationReissuePass,
            self::EventsRegistrationViewAll,
            self::EventsRosterView,
            self::EventsRegistrationManage,
            self::EventsAttendanceTake,
            self::EventsCheckInMake,
            self::EventsRegistrationConfirmAddress,
            self::EventsWaitlistView,
            self::EventsWaitlistLeave,
            self::EventsWaitlistAccept => Area::Events,
            // The calendar feeds part.
            self::EventsCalendarFeedManage => Area::Events,
            // The class requests part.
            self::EventsClassRequestRequest,
            self::EventsClassRequestView,
            self::EventsClassRequestManage => Area::Events,
            // The teaching offers part.
            self::EventsTeachingOfferOffer,
            self::EventsTeachingOfferView,
            self::EventsTeachingOfferManage,
            self::EventsTeachingOfferDecide,
            self::EventsInstructorApplicationApply,
            self::EventsInstructorApplicationView,
            self::EventsInstructorApplicationManage,
            self::EventsInstructorApplicationDecide => Area::Events,
            // The class change requests part.
            self::EventsChangeRequestMake,
            self::EventsChangeRequestView,
            self::EventsChangeRequestDecide => Area::Events,
            // The no-shows part.
            self::EventsRegistrationBlockView,
            self::EventsRegistrationBlockDecide,
            self::EventsRegistrationAppealNoShow => Area::Events,
            // The closures part.
            self::EventsClosureView,
            self::EventsClosureDeclare => Area::Events,
            // The time entries part.
            self::EventsTimeEntryRecord,
            self::EventsTimeEntryView => Area::Events,
            self::MoneyTimeEntryCorrect => Area::Money,
            // The event walk-ins part.
            self::EventsWalkInCodeMake => Area::Events,
            // The instructor pay part.
            self::MoneyPayArrangementSet,
            self::MoneyInstructorPayView,
            self::MoneyInstructorPayManage,
            self::MoneyInstructorEarningQuestion => Area::Money,
            // The search part.
            self::SystemSearchOwn,
            self::SystemSearchView,
            self::SystemSearchManage => Area::System,
            // The activity part.
            self::MembersActivityView => Area::Members,
            self::AccessRecordView => Area::Access,
            // Who is in the building.
            self::AccessPresenceView => Area::Access,
            // The identity checks part.
            self::MembersIdentityCheckRecord,
            self::MembersIdentityCheckView => Area::Members,
            // The referrals part.
            self::MembersReferralOwn => Area::Members,

            // The certifications part.
            self::CertificationsCertificationView,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingView,
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => Area::Certifications,
        };
    }

    /**
     * The level of its area the permission is held at, or null when it stands apart from the levels (PRM-2).
     */
    public function level(): ?Level
    {
        return match ($this) {
            self::MembersPersonList,
            self::MembersPersonView,
            self::MembersMembershipList,
            self::MembersMembershipView,
            self::MembersPlanView,
            self::MessagesNotificationView,
            self::MessagesRecordView,
            self::SystemRoleView,
            self::SystemClientView,
            self::SystemIntegrationKeyView,
            self::SystemPluginView,
            self::SystemPluginPageView,
            self::SystemWebhookSubscriptionView,
            self::SystemWebhookDeliveryView,
            self::SystemIncomingWebhookView,
            self::SystemJobView,
            self::SystemAuditView,
            self::SystemLogView,
            self::SystemBackupView,
            self::SystemRateLimitView,
            self::SystemSettingView,
            self::SystemImportView => Level::View,
            self::MembersPersonViewAge,
            self::MembersPersonCreate,
            self::MembersPersonUpdate,
            self::MembersPersonCorrect,
            self::MembersPersonRefresh,
            self::MembersGuardianManage,
            self::MessagesChatAccountTie,
            self::SystemWebhookDeliveryReplay,
            self::SystemIncomingWebhookReplay,
            self::SystemJobRetry => Level::Edit,
            self::MembersPersonMerge,
            self::MembersMembershipAssign,
            self::MoneyPlanManage,
            self::MessagesNotificationManage,
            self::SystemClientManage,
            self::SystemIntegrationKeyManage,
            self::SystemPluginManage,
            self::SystemWebhookSubscriptionManage,
            self::SystemJobSchedule,
            self::SystemAddressBlock,
            self::SystemSettingManage,
            self::SystemImportRun,
            self::SystemQueueManage => Level::Manage,
            self::MembersPersonMergeWithSignIn,
            self::MembersPersonSuspend,
            self::MembersSignInAddressChangeForAnother,
            self::MembersSecondFactorReset,
            self::MembersSignInRevoke,
            self::ReportsPersonalDataExport,
            self::SystemGlobalAdmin,
            self::SystemPluginChangeKeys,
            self::SystemCallerAddressState => null,
            self::MembersSignInOwn,
            self::SystemQueueWork => Level::None,
            // The agreements part.
            self::MembersAgreementView => Level::View,
            self::MembersAgreementSign => Level::None,
            self::MembersAgreementManage => Level::Manage,
            self::MembersAgreementRecordPaper => Level::Edit,
            // The membership changes part.
            self::MembersMembershipChange,
            self::MembersHouseholdManage => Level::Edit,
            self::MembersMembershipInvitationRespond => Level::None,
            // The joining part.
            self::MembersJoiningOwn => Level::None,
            self::MembersJoiningApprove => Level::Manage,
            // The hand-overs part.
            self::MembersHandOverStart => Level::Edit,
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => Level::None,
            // The directory part.
            self::MembersProfileFieldManage => Level::Manage,
            self::MembersDirectoryOwn,
            self::MembersDirectorySearch => Level::None,
            self::MembersPrivatePhotoSet => null,
            self::MembersCourseFieldSet => null,
            // The app data part.
            self::MembersAppDataOwn => Level::None,
            // The services part.
            self::MembersRecurringItemView,
            self::MembersRecurringItemList,
            self::MembersItemUnitView,
            self::MembersItemWaitlistView => Level::View,
            self::MembersRecurringItemTake,
            self::MembersItemWaitlistJoin => Level::None,
            self::MembersRecurringItemAssign,
            self::MembersItemUnitManage,
            self::MembersItemWaitlistLeave => Level::Edit,
            self::MoneyItemManage => Level::Manage,
            // The ledger part.
            self::MoneyInvoiceList,
            self::MoneyInvoiceView,
            self::MoneyPaymentList,
            self::MoneyPaymentView => Level::View,
            self::MoneyInvoicePay,
            self::MoneyPaymentRecordOutside => Level::Edit,
            // Every line raised by hand carries an amount the admin types, which only the treasurer's
            // level gives (PAY-19).
            self::MoneyInvoiceRaise,
            self::MoneyInvoiceAdjust,
            self::MoneyCreditPayOut => Level::Manage,
            // The payments part.
            self::MoneyPaymentMethodView => Level::View,
            self::MoneyPaymentMethodChange => Level::None,
            self::MoneyChargeSettleByHand => Level::Edit,
            // The billing part.
            self::MoneyAccountView,
            self::MoneyBillingView => Level::View,
            self::MoneyBillingRun => Level::Manage,
            // The recovery part.
            self::MoneyRecoveryList,
            self::MoneyRecoveryView => Level::View,
            self::MoneyRecoveryWork => Level::Edit,
            self::MoneyRecoveryManage => Level::Manage,
            // The payment reports part.
            self::MoneyPaymentRefund => Level::Manage,
            self::MoneyDisputeView => Level::View,
            self::MoneyDisputeWork => Level::Edit,
            // The pricing part.
            self::MoneyTaxTableView,
            self::MoneyDiscountCodeView => Level::View,
            self::MoneyTaxTableManage,
            self::MoneyDiscountCodeManage => Level::Manage,
            // The donations part.
            self::MoneyDonationList,
            self::MoneyDonationView => Level::View,
            self::MoneyDonationStop => Level::None,
            // The legacy subscriptions part.
            self::MoneyLegacySubscriptionView,
            self::MoneyHeldPaymentView => Level::View,
            self::MoneyLegacySubscriptionManage => Level::Manage,
            self::MoneyHeldPaymentAssign => Level::Edit,
            // The read-in part.
            self::MoneyOutsideSaleView,
            self::MoneyReconciliationView => Level::View,
            self::MoneyReconciliationRun => Level::Edit,
            self::MoneyAccountingExport => Level::Manage,
            // The billing switch part.
            self::MoneySwitchView => Level::View,
            self::MoneySwitchManage => Level::Manage,
            // The notifications part.
            self::MessagesPreferenceView => Level::View,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentGive => Level::None,
            self::MessagesTextConsentWithdraw => Level::Edit,
            // The mailing lists part.
            self::MessagesSubscriptionOwn => Level::None,
            self::MessagesListView => Level::View,
            self::MessagesListViewMembers => Level::Edit,
            self::MessagesListManage => Level::Manage,
            // The blasts part.
            self::MessagesBlastView => Level::View,
            self::MessagesBlastWrite,
            self::MessagesBlastSend => Level::Edit,
            // The channels part.
            self::MessagesChannelView => Level::View,
            self::MessagesChannelManage => Level::Manage,
            // The pages part.
            self::MessagesDocumentRead => Level::None,
            self::MessagesDocumentViewAll => Level::View,
            self::MessagesDocumentManage => Level::Manage,
            // The reports part.
            self::ReportsReportRun => Level::View,
            self::ReportsSavedViewOwn => Level::None,
            self::ReportsScheduleManage => Level::Manage,
            self::ReportsMetricView => Level::View,
            // The checkout guard part.
            self::SystemCheckoutView => Level::View,
            self::SystemCheckoutManage => Level::Manage,
            // Signing in on a frontend.
            self::SystemSignInPass => null,
            // The access part.
            self::AccessCheckStart => Level::Manage,
            // The badges part: enrolling is one's own alone, which no level gives; revoking another's stands
            // apart, given to the role that binds cards (ACC-18).
            self::AccessBadgeEnrollmentEnroll => Level::None,
            self::AccessBadgeEnrollmentView => Level::View,
            self::AccessBadgeEnrollmentRevoke => null,
            // The access cards part: assigning and unassigning stand apart from the levels.
            self::AccessAccessCardView => Level::View,
            self::AccessAccessCardAssign,
            self::AccessAccessCardUnassign => null,
            // The hardware part.
            self::AccessHardwareView => Level::View,
            self::AccessHardwareManage => Level::Manage,
            // The tools and areas part.
            self::AccessToolView,
            self::AccessAreaView => Level::View,
            self::AccessOutOfServiceMark => Level::Edit,
            self::AccessToolManage,
            self::AccessAreaManage => Level::Manage,
            // The events part.
            self::EventsCourseView,
            self::EventsCourseInstructorView,
            self::EventsDemandView,
            self::EventsEventViewAll => Level::View,
            self::EventsCategoryManage,
            self::EventsCourseManage,
            self::EventsCourseInstructorManage,
            self::EventsEventManage => Level::Manage,
            self::EventsEventRead,
            // An instructor of a course schedules a class of it through a relationship alone.
            self::EventsClassSchedule => Level::None,
            // An instructor of an event changes its text and messages its registrants, and so does whoever
            // manages events; an instructor of a course changes its text, and so does whoever manages courses.
            self::EventsEventTextEdit,
            self::EventsCourseTextEdit,
            self::EventsRegistrantMessageSend => Level::Manage,
            // The registrations part: a person registers and cancels their own through a relationship
            // alone; a role that views events reads every person's registrations, and a role that
            // manages events cancels every registration.
            self::EventsRegistrationRegister,
            self::EventsRegistrationConfirmAddress => Level::None,
            self::EventsRegistrationView,
            self::EventsRegistrationViewAll,
            self::EventsRosterView,
            self::EventsWaitlistView => Level::View,
            self::EventsRegistrationCancel,
            self::EventsRegistrationReissuePass,
            self::EventsRegistrationManage,
            self::EventsWaitlistLeave,
            self::EventsWaitlistAccept => Level::Manage,
            self::EventsAttendanceTake,
            self::EventsCheckInMake => Level::Edit,
            // The calendar feeds part: a person's own feed alone, which no level gives.
            self::EventsCalendarFeedManage => Level::None,
            // The class requests part: a person asks for themselves through a relationship alone.
            self::EventsClassRequestRequest => Level::None,
            self::EventsClassRequestView => Level::View,
            self::EventsClassRequestManage => Level::Edit,
            self::EventsTeachingOfferOffer => Level::None,
            self::EventsTeachingOfferView => Level::View,
            self::EventsTeachingOfferManage => Level::None,
            self::EventsTeachingOfferDecide => Level::Manage,
            self::EventsInstructorApplicationApply => Level::None,
            self::EventsInstructorApplicationView => Level::View,
            self::EventsInstructorApplicationManage => Level::None,
            self::EventsInstructorApplicationDecide => Level::Manage,
            // The class change requests part: an instructor asks through the relationship alone; a role
            // that runs events reads every request and decides it.
            self::EventsChangeRequestMake => Level::None,
            self::EventsChangeRequestView,
            self::EventsChangeRequestDecide => Level::Manage,
            // The no-shows part: a role that sees events reads the blocks; deciding one stands apart, given
            // to the board.
            self::EventsRegistrationBlockView => Level::View,
            self::EventsRegistrationBlockDecide => null,
            // A person appeals their own no-show through a relationship alone.
            self::EventsRegistrationAppealNoShow => Level::None,
            // The closures part: a role that sees events reads them; the highest level declares and lifts.
            self::EventsClosureView => Level::View,
            self::EventsClosureDeclare => Level::Manage,
            // The time entries part: an instructor records their own through the relationship alone; a role
            // that sees events reads them, and the manage level of money corrects them.
            self::EventsTimeEntryRecord => Level::None,
            self::EventsTimeEntryView => Level::View,
            self::MoneyTimeEntryCorrect => Level::Manage,
            // The event walk-ins part: an instructor makes a code through the relationship alone.
            self::EventsWalkInCodeMake => Level::None,
            // The instructor pay part: setting stands apart, given to the events role and the treasurer; a
            // role that sees money reads it.
            self::MoneyPayArrangementSet => null,
            self::MoneyInstructorPayView => Level::View,
            self::MoneyInstructorPayManage => Level::Manage,
            // An instructor questions their own line through the relationship alone.
            self::MoneyInstructorEarningQuestion => Level::None,
            // The search part.
            self::SystemSearchOwn,
            self::SystemSearchView => Level::View,
            self::SystemSearchManage => Level::Manage,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => Level::View,
            // Who is in the building: it stands apart from the levels (SEC-67).
            self::AccessPresenceView => null,
            // The identity checks part: each stands apart from the levels, so that the people who teach the
            // orientation can be given the check without the rest of the members area (MEM-22).
            self::MembersIdentityCheckRecord,
            self::MembersIdentityCheckView => null,
            // The referrals part: it stands apart from the levels, and good standing gives it for one's own record.
            self::MembersReferralOwn => null,

            // The certifications part.
            self::CertificationsCertificationView,
            self::CertificationsHoldingView => Level::View,
            self::CertificationsHoldingGrant => Level::Edit,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingRevoke => Level::Manage,
        };
    }

    /**
     * The relationships to a record through which a person holds the permission for that record (PRM-15).
     *
     * @return list<Relationship>
     */
    public function relationships(): array
    {
        return match ($this) {
            self::MembersSignInOwn,
            self::MembersSignInRevoke,
            self::MessagesRecordView,
            self::SystemRoleView => [Relationship::Own],
            self::MembersPersonUpdate => [Relationship::Own, Relationship::Guardian],
            self::MembersMembershipView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::MembersPersonView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::Guardian, Relationship::Student],
            // An instructor lists their students, and nobody else, by the relationship alone (EVT-1).
            self::MembersPersonList => [Relationship::Student],
            self::SystemQueueWork => [Relationship::QueueRole],
            // The agreements part.
            self::MembersAgreementView => [Relationship::Own, Relationship::Guardian],
            self::MembersAgreementSign => [Relationship::Own, Relationship::Guardian, Relationship::ScopeSubject],
            // The membership changes part.
            self::MembersMembershipChange => [Relationship::Own, Relationship::Payer],
            self::MembersHouseholdManage => [Relationship::Payer],
            self::MembersMembershipInvitationRespond => [Relationship::ScopeSubject],
            // The joining part.
            self::MembersJoiningOwn => [Relationship::Own, Relationship::ScopeSubject],
            // The hand-overs part.
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => [Relationship::ScopeSubject],
            // The directory part.
            self::MembersDirectoryOwn => [Relationship::Own],
            // The app data part.
            self::MembersAppDataOwn => [Relationship::Own],
            // The services part.
            // A monthly donation's stop link reads and ends its one recurring item (PAY-18, SEC-32).
            self::MembersRecurringItemView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::ScopeSubject],
            self::MembersRecurringItemTake => [Relationship::Own, Relationship::Payer, Relationship::ScopeSubject],
            self::MembersItemWaitlistJoin,
            self::MembersItemWaitlistLeave => [Relationship::Own, Relationship::Payer],
            self::MembersItemWaitlistView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            // The ledger part.
            self::MoneyInvoiceView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::ScopeSubject],
            self::MoneyInvoicePay => [Relationship::Own, Relationship::ScopeSubject],
            self::MoneyPaymentView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            // The payments part.
            self::MoneyPaymentMethodView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::MoneyPaymentMethodChange => [Relationship::Own, Relationship::ScopeSubject],
            // The billing part.
            self::MoneyAccountView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            // The recovery part.
            self::MoneyRecoveryView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::ScopeSubject],
            // The donations part.
            self::MoneyDonationView,
            self::MoneyDonationStop => [Relationship::Own, Relationship::ScopeSubject],
            // The legacy subscriptions part.
            self::MoneyLegacySubscriptionView => [Relationship::Own, Relationship::Payer],
            // The notifications part.
            self::MessagesPreferenceView,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentWithdraw => [Relationship::Own],
            self::MessagesTextConsentGive => [Relationship::Own, Relationship::ScopeSubject],
            // The mailing lists part.
            self::MessagesSubscriptionOwn => [Relationship::Own, Relationship::ScopeSubject],
            // The pages part.
            self::MessagesDocumentRead => [Relationship::Audience],
            // A document that must be signed is written by whoever manages agreements, and by nobody else; one that goes
            // with certifications, need not be signed and is not in the menu by their stewards as well (CNT-7).
            self::MessagesDocumentManage => [Relationship::AgreementManager, Relationship::CertificationSteward],
            // The reports part.
            self::ReportsSavedViewOwn => [Relationship::Own],
            // The access part: no relationship gives the check.
            self::AccessCheckStart => [],
            // The badges part: a person enrolls, lists and revokes their own phones.
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentView,
            self::AccessBadgeEnrollmentRevoke => [Relationship::Own],
            // The access cards part: a person sees and unassigns their own, and assigns none to themselves.
            self::AccessAccessCardView,
            self::AccessAccessCardUnassign => [Relationship::Own],
            self::AccessAccessCardAssign => [],
            // The hardware part: hardware is the organization's, and nobody's own.
            self::AccessHardwareView,
            self::AccessHardwareManage => [],
            // The tools and areas part: each is the organization's, and nobody's own.
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => [],
            // The events part.
            self::EventsEventRead => [Relationship::Audience],
            // A person reads the courses they can come to.
            self::EventsCourseView => [Relationship::Audience],
            // Who teaches a course is read through a role alone.
            self::EventsCourseInstructorView => [],
            // An instructor marks themselves active or not for a course they teach.
            self::EventsCourseInstructorManage => [Relationship::Own, Relationship::CourseInstructor],
            // A person who teaches a course reads the numbers of its demand.
            self::EventsDemandView => [Relationship::CourseInstructor],
            // A person reads what they may schedule, and an instructor of a course schedules a class of it.
            self::EventsClassSchedule => [Relationship::Own, Relationship::CourseInstructor],
            // An instructor of a class changes its text and messages its registrants, for that class alone.
            self::EventsEventTextEdit,
            self::EventsRegistrantMessageSend => [Relationship::Instructor],
            // A person on a course's list of instructors changes its description and picture, for that course alone.
            self::EventsCourseTextEdit => [Relationship::CourseInstructor],
            // The registrations part.
            // A registration's links reach the one registration each was issued for (SEC-32).
            self::EventsRegistrationRegister => [Relationship::Own, Relationship::Guardian],
            // An adult on a family account reads the registrations of everyone on it (D142).
            self::EventsRegistrationView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::Guardian, Relationship::ScopeSubject],
            self::EventsRegistrationCancel => [Relationship::Own, Relationship::Guardian, Relationship::ScopeSubject],
            self::EventsRegistrationReissuePass => [Relationship::Own, Relationship::Guardian],
            self::EventsRegistrationConfirmAddress => [Relationship::ScopeSubject],
            // An instructor of a class reads its roster and takes its attendance, for that class alone.
            self::EventsRosterView,
            self::EventsAttendanceTake,
            self::EventsCheckInMake => [Relationship::Instructor],
            // A place on a waitlist is its person's, and its link reaches that one place.
            self::EventsWaitlistView,
            self::EventsWaitlistLeave,
            self::EventsWaitlistAccept => [Relationship::Own, Relationship::ScopeSubject],
            // The calendar feeds part: a person makes the address of their own feed.
            self::EventsCalendarFeedManage => [Relationship::Own],
            // The class requests part: a request is its person's.
            self::EventsClassRequestRequest,
            self::EventsClassRequestView,
            self::EventsClassRequestManage => [Relationship::Own],
            self::EventsTeachingOfferOffer,
            self::EventsTeachingOfferView,
            self::EventsTeachingOfferManage => [Relationship::Own],
            self::EventsTeachingOfferDecide => [],
            self::EventsInstructorApplicationApply,
            self::EventsInstructorApplicationView,
            self::EventsInstructorApplicationManage => [Relationship::Own],
            self::EventsInstructorApplicationDecide => [],
            // The class change requests part: an instructor asks of their own class, and reads its requests.
            self::EventsChangeRequestMake,
            self::EventsChangeRequestView => [Relationship::Instructor],
            self::EventsChangeRequestDecide => [],
            // The no-shows part: nobody decides their own block through a relationship.
            self::EventsRegistrationBlockView,
            self::EventsRegistrationBlockDecide => [],
            // The person, their guardian, and the link the no-show's notice carries.
            self::EventsRegistrationAppealNoShow => [Relationship::Own, Relationship::Guardian, Relationship::ScopeSubject],
            // The closures part: a closure is the organization's, and nobody's own.
            self::EventsClosureView,
            self::EventsClosureDeclare => [],
            // The time entries part: an instructor presses for themselves, the person the path names, at a
            // meeting of a class they teach, and reads the class's entries.
            self::EventsTimeEntryRecord => [Relationship::Own, Relationship::Instructor],
            self::EventsTimeEntryView => [Relationship::Instructor],
            self::MoneyTimeEntryCorrect => [],
            // The event walk-ins part: an instructor lets a person into an event they teach.
            self::EventsWalkInCodeMake => [Relationship::Instructor],
            // The instructor pay part: a person reads their own earnings; nothing else is anyone's own.
            self::MoneyInstructorPayView,
            self::MoneyInstructorEarningQuestion => [Relationship::Own],
            self::MoneyPayArrangementSet,
            self::MoneyInstructorPayManage => [],

            // The certifications part: a person sees their own holdings, and an adult of a household those
            // of its people (D142). A definition is the organization's, and nobody's own.
            self::CertificationsHoldingView => [Relationship::Own, Relationship::HouseholdAdult],
            self::CertificationsCertificationView,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => [],
            // The search part.
            self::SystemSearchOwn => [Relationship::Own],
            // The identity checks part: a person sees their own checks, and records none. Recording one, and
            // keeping a private photo, is given by a role or a certification that carries it by name.
            self::MembersIdentityCheckView => [Relationship::Own],
            default => [],
        };
    }

    /**
     * Whether holding the permission lets the holder read personal data.
     */
    public function readsPersonalData(): bool
    {
        return match ($this) {
            self::MembersPersonList,
            self::MembersPersonView,
            self::MembersPersonViewAge,
            self::MembersMembershipList,
            self::MembersMembershipView,
            self::MessagesRecordView,
            self::SystemWebhookDeliveryView,
            self::SystemWebhookDeliveryReplay,
            self::SystemIncomingWebhookView,
            self::SystemAuditView,
            self::SystemLogView => true,
            // The agreements part.
            self::MembersAgreementView => true,
            // The directory part.
            self::MembersDirectorySearch => true,
            // The services part.
            self::MembersRecurringItemView,
            self::MembersRecurringItemList,
            self::MembersItemUnitView,
            self::MembersItemWaitlistView => true,
            // The ledger part.
            self::MoneyInvoiceList,
            self::MoneyInvoiceView,
            self::MoneyPaymentList,
            self::MoneyPaymentView => true,
            // The payments part.
            self::MoneyPaymentMethodView => true,
            // The billing part.
            self::MoneyAccountView,
            self::MoneyBillingView => true,
            // The recovery part.
            self::MoneyRecoveryList,
            self::MoneyRecoveryView => true,
            // The payment reports part.
            self::MoneyDisputeView => true,
            // The donations part.
            self::MoneyDonationList,
            self::MoneyDonationView => true,
            // The legacy subscriptions part.
            self::MoneyLegacySubscriptionView,
            self::MoneyHeldPaymentView => true,
            // The read-in part: the accounting export's file names payers.
            self::MoneyOutsideSaleView,
            self::MoneyAccountingExport => true,
            // The billing switch part.
            self::MoneySwitchView => true,
            // The mailing lists part.
            self::MessagesListViewMembers => true,
            // The channels part.
            self::MessagesChannelView => true,
            // The reports part: running a report reads the people it is about.
            self::ReportsReportRun => true,
            // The access part: the check names only the holder of the code shown, by a short name.
            self::AccessCheckStart => false,
            // The badges part: listing reads whose phones they are.
            self::AccessBadgeEnrollmentView => true,
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentRevoke => false,
            // The access cards part: listing reads whose cards they are.
            self::AccessAccessCardView => true,
            self::AccessAccessCardAssign,
            self::AccessAccessCardUnassign => false,
            // The hardware part: a piece's answer names who added it, and nothing else of a person.
            self::AccessHardwareView,
            self::AccessHardwareManage => false,
            // The tools and areas part: an answer names nobody.
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => true,
            // Who is in the building: the roster names the people inside.
            self::AccessPresenceView => true,
            // The identity checks part: listing reads whose checks they are; recording reads nothing.
            self::MembersIdentityCheckView => true,
            self::MembersIdentityCheckRecord => false,
            // The referrals part: a member reads their own referrals, which name nobody they joined with.
            self::MembersReferralOwn => false,
            // A course's fields: its holder reads the present value of each field they may set.
            self::MembersCourseFieldSet => true,
            // The registrations part: a registration names its person, and so does the roster attendance is
            // taken on.
            self::EventsRegistrationView,
            self::EventsRegistrationViewAll,
            self::EventsAttendanceTake,
            self::EventsCheckInMake,
            self::EventsRosterView,
            self::EventsWaitlistView => true,
            // The class requests part: a request names its person.
            self::EventsClassRequestView => true,
            // The teaching offers part: an offer names its instructor, and so does deciding it.
            self::EventsTeachingOfferView,
            self::EventsTeachingOfferDecide,
            self::EventsInstructorApplicationView,
            self::EventsInstructorApplicationDecide => true,
            // The class change requests part: a request names who asked and who decided.
            self::EventsChangeRequestView,
            self::EventsChangeRequestDecide => true,
            self::EventsChangeRequestMake => false,
            // The no-shows part: a block names its person and who decided it.
            self::EventsRegistrationBlockView,
            self::EventsRegistrationBlockDecide => true,
            // The closures part: a closure is the organization's, and the names of who declared and lifted
            // it go only to a caller who may see them.
            self::EventsClosureView,
            self::EventsClosureDeclare => false,
            // The time entries part: the list names who taught each meeting and when they worked.
            self::EventsTimeEntryView => true,
            self::EventsTimeEntryRecord,
            self::MoneyTimeEntryCorrect => false,
            // The event walk-ins part: a code names nobody.
            self::EventsWalkInCodeMake => false,
            // The instructor pay part: the shares name each instructor and what part of the pay is theirs.
            self::MoneyInstructorPayView => true,
            self::MoneyPayArrangementSet => false,
            self::MoneyInstructorPayManage => false,
            // A question is on one's own line, whose instructor is the caller.
            self::MoneyInstructorEarningQuestion => false,

            // The certifications part: a holding names its person; a definition names nobody.
            self::CertificationsHoldingView => true,
            self::CertificationsCertificationView,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => false,
            default => false,
        };
    }

    /**
     * Whether a person holds the permission by being in good standing or in grace, with no role and no
     * relationship to a record (DIR-2, R190). A key holds none of these that no role gives (PRM-12); one a role
     * may carry by name, as referring new members, a key given it holds for every record.
     */
    public function heldInGoodStanding(): bool
    {
        return match ($this) {
            self::MembersDirectorySearch => true,
            // The referrals part: for one's own record alone ({@see heldInGoodStandingForOwnRecordAlone()}).
            self::MembersReferralOwn => true,
            // The access part.
            self::AccessCheckStart => false,
            // The hardware part.
            self::AccessHardwareView,
            self::AccessHardwareManage => false,
            // The tools and areas part: a member sees every tool and what it would take to use it (CERT-10).
            self::AccessToolView => true,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
            // The certifications part.
            self::CertificationsCertificationView,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingView,
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => false,
            default => false,
        };
    }

    /**
     * Whether good standing gives the permission for the person's own record alone, and not for every record
     * as it gives the others it gives (REF-1, SEC-10): a member gets their own referral code and lists their own
     * referrals, and reaches nobody else's. A role or a key that holds it holds it for every record.
     */
    public function heldInGoodStandingForOwnRecordAlone(): bool
    {
        return $this === self::MembersReferralOwn;
    }

    /**
     * Whether the permission is given only within a limit, and held for every record gives nothing (PRM-5):
     * a course's fields, which are read from the course a holding is limited to, so there is nothing to
     * reach without one.
     */
    public function givenOnlyWithinLimit(): bool
    {
        return $this === self::MembersCourseFieldSet;
    }

    /**
     * The types of record a holding of the permission may be limited to, so that the holder has it only
     * for that one record (PRM-5, R190): sending may be limited to one mailing list. Empty where a
     * holding of it is never limited.
     *
     * @return list<HoldingLimitType>
     */
    public function mayBeLimitedTo(): array
    {
        return match ($this) {
            self::MessagesBlastSend => [HoldingLimitType::MailingList],
            // The access part.
            self::AccessCheckStart => [],
            // The badges part.
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentView,
            self::AccessBadgeEnrollmentRevoke => [],
            // The access cards part: a course's instructor certification may carry seeing and assigning a
            // person's cards within its course, which reaches the holder's students through it (PRM-5).
            self::AccessAccessCardView,
            self::AccessAccessCardAssign => [HoldingLimitType::Course],
            self::AccessAccessCardUnassign => [],
            // The identity checks part: the same, for recording and reading a person's checks (MEM-18).
            self::MembersIdentityCheckRecord,
            self::MembersIdentityCheckView => [HoldingLimitType::Course],
            // A course's fields: held only within a course, whose list says which fields (EVT-1).
            self::MembersCourseFieldSet => [HoldingLimitType::Course],
            // The hardware part: an area's steward keeps the hardware of their area (D126, D284).
            self::AccessHardwareView,
            self::AccessHardwareManage => [HoldingLimitType::Area],
            // The tools and areas part: an area's steward keeps their own area and everything inside it.
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => [HoldingLimitType::Area],
            // The access record: an area's steward reads the checks made at their area (R608).
            self::AccessRecordView => [HoldingLimitType::Area],
            // The certifications part: an area's steward keeps the certifications managed from their area,
            // and an instructor for their own classes sees, grants and revokes what their course grants or
            // refreshes (PRM-5).
            self::CertificationsCertificationManage => [HoldingLimitType::Area],
            self::CertificationsCertificationView,
            self::CertificationsHoldingView,
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => [HoldingLimitType::Area, HoldingLimitType::Course],
            default => [],
        };
    }
}
