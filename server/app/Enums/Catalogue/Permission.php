<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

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
    /** List and search the people on record. */
    case MembersPersonList = 'members.person.list';

    /** Read one person's record, showing only the fields this caller may see. */
    case MembersPersonView = 'members.person.view';

    /**
     * See a person's date of birth. No action asks for it alone: it decides whether the date of birth is shown
     * on a person's record.
     *
     * @see docs/design.md SEC-6
     */
    case MembersPersonViewAge = 'members.person.viewAge';

    /** Start a new person's record. */
    case MembersPersonCreate = 'members.person.create';

    /** Change a person's contact details and emergency contact. */
    case MembersPersonUpdate = 'members.person.update';

    /** Change a person's name or date of birth. */
    case MembersPersonCorrect = 'members.person.correct';

    /**
     * Merge two records where neither has a sign-in.
     *
     * @see docs/design.md MEM-14
     */
    case MembersPersonMerge = 'members.person.merge';

    /**
     * Merge two records where either has a sign-in.
     *
     * @see docs/design.md MEM-14, PRM-2
     */
    case MembersPersonMergeWithSignIn = 'members.person.mergeWithSignIn';

    /**
     * Suspend or reinstate a person.
     *
     * @see docs/design.md MEM-10, PRM-2
     */
    case MembersPersonSuspend = 'members.person.suspend';

    /**
     * Bring one person's record up to date from the import source on the spot.
     *
     * @see docs/design.md MIG-29
     */
    case MembersPersonRefresh = 'members.person.refresh';

    /**
     * Add or remove a guardian on a person's record.
     *
     * @see docs/design.md AGE-8
     */
    case MembersGuardianManage = 'members.guardian.manage';

    /** List and search memberships. */
    case MembersMembershipList = 'members.membership.list';

    /** Read a person's memberships, their standing and their household. */
    case MembersMembershipView = 'members.membership.view';

    /**
     * Assign a membership, sponsored without charge or to be paid, and end one early.
     *
     * @see docs/design.md MEM-11
     */
    case MembersMembershipAssign = 'members.membership.assign';

    /** Read the plans. */
    case MembersPlanView = 'members.plan.view';

    /**
     * Read and end one's own tokens and sign-in sessions, create and revoke one's own personal access tokens,
     * and ask for a reauthentication.
     *
     * @see docs/design.md SEC-21, API-18, SEC-59
     */
    case MembersSignInOwn = 'members.signIn.own';

    /**
     * Change another person's sign-in address, after checking a photo ID.
     *
     * @see docs/design.md MEM-21, PRM-2
     */
    case MembersSignInAddressChangeForAnother = 'members.signInAddress.changeForAnother';

    /**
     * Reset a person's second factor.
     *
     * @see docs/design.md SEC-61, PRM-2
     */
    case MembersSecondFactorReset = 'members.secondFactor.reset';

    /**
     * Create a plan, and change a plan and its price.
     *
     * @see docs/design.md MEM-3, PRM-2
     */
    case MoneyPlanManage = 'money.plan.manage';

    /**
     * Read the catalogue of notifications.
     *
     * @see docs/design.md NTF-1
     */
    case MessagesNotificationView = 'messages.notification.view';

    /**
     * Edit a notification's wording and the shared places it is sent to, preview it and send oneself a test.
     *
     * @see docs/design.md NTF-1, SLK-5
     */
    case MessagesNotificationManage = 'messages.notification.manage';

    /**
     * Read the record of the messages sent to a person.
     *
     * @see docs/design.md MSG-8
     */
    case MessagesRecordView = 'messages.record.view';

    /**
     * Link a person to their account at a chat service manually, or unlink it.
     *
     * @see docs/design.md SLK-2
     */
    case MessagesChatAccountTie = 'messages.chatAccount.tie';

    /**
     * Export personal data, by any path. No action asks for it alone. It is needed to mark a webhook as
     * carrying personal data, and to create an API key that reads personal data.
     *
     * @see docs/design.md REP-7, PRM-2, INT-8, PRM-12
     */
    case ReportsPersonalDataExport = 'reports.personalData.export';

    /**
     * The global admin permission. Give, change or end a person's role, and create, change or delete a role and
     * what it may do.
     *
     * @see docs/design.md PRM-7, D141
     */
    case SystemGlobalAdmin = 'system.globalAdmin';

    /**
     * Read the roles, who has each, and what a person may do and which role gives it.
     *
     * @see docs/design.md PRM-8
     */
    case SystemRoleView = 'system.role.view';

    /**
     * Read the registered clients.
     *
     * @see docs/design.md API-14
     */
    case SystemClientView = 'system.client.view';

    /**
     * Register, change or remove a client.
     *
     * @see docs/design.md API-14
     */
    case SystemClientManage = 'system.client.manage';

    /**
     * Read the API keys and the health of each.
     *
     * @see docs/design.md INT-14
     */
    case SystemIntegrationKeyView = 'system.integrationKey.view';

    /**
     * Create, change, replace or revoke an API key.
     *
     * @see docs/design.md API-22, PRM-12
     */
    case SystemIntegrationKeyManage = 'system.integrationKey.manage';

    /**
     * Read the installed plugins and their recent errors.
     *
     * @see docs/design.md ADM-4
     */
    case SystemPluginView = 'system.plugin.view';

    /**
     * Open the list of plugins and a plugin's page. It shows nothing by itself: each section of the page needs
     * its own permission as well, and a plugin of which the person may see no section is not found.
     *
     * @see docs/design.md INT-6, R575
     */
    case SystemPluginPageView = 'system.pluginPage.view';

    /**
     * Change a plugin's state and run its test.
     *
     * @see docs/design.md INT-15, SEC-25
     */
    case SystemPluginManage = 'system.plugin.manage';

    /**
     * Change a plugin's keys and settings.
     *
     * @see docs/design.md INT-6, PRM-2
     */
    case SystemPluginChangeKeys = 'system.plugin.changeKeys';

    /**
     * Read the outgoing webhook subscriptions.
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookSubscriptionView = 'system.webhookSubscription.view';

    /**
     * Add, change or remove an outgoing webhook subscription.
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookSubscriptionManage = 'system.webhookSubscription.manage';

    /**
     * Read the delivery log of outgoing webhooks.
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookDeliveryView = 'system.webhookDelivery.view';

    /**
     * Resend an outgoing webhook delivery.
     *
     * @see docs/design.md INT-8
     */
    case SystemWebhookDeliveryReplay = 'system.webhookDelivery.replay';

    /**
     * Read the log of incoming webhooks, stored messages included.
     *
     * @see docs/design.md INT-9
     */
    case SystemIncomingWebhookView = 'system.incomingWebhook.view';

    /**
     * Retry a stored incoming webhook, or give up one that failed.
     *
     * @see docs/design.md OPS-13, R213
     */
    case SystemIncomingWebhookReplay = 'system.incomingWebhook.replay';

    /**
     * Read the scheduled jobs, their runs and the job queue.
     *
     * @see docs/design.md OPS-4, OPS-12
     */
    case SystemJobView = 'system.job.view';

    /**
     * Schedule a job, or remove one a person scheduled.
     *
     * @see docs/design.md OPS-12
     */
    case SystemJobSchedule = 'system.job.schedule';

    /** Try a failed item of the job queue again. */
    case SystemJobRetry = 'system.job.retry';

    /**
     * Read the audit trail.
     *
     * @see docs/design.md AUD-7
     */
    case SystemAuditView = 'system.audit.view';

    /**
     * Search the logs.
     *
     * @see docs/design.md LOG-4
     */
    case SystemLogView = 'system.log.view';

    /**
     * See the last successful backup and the last tested restore, and whether the backup is out of date.
     *
     * @see docs/design.md OPS-36
     */
    case SystemBackupView = 'system.backup.view';

    /**
     * See what is being limited, and the blocked addresses.
     *
     * @see docs/design.md SEC-7
     */
    case SystemRateLimitView = 'system.rateLimit.view';

    /**
     * Block an address or a range, or unblock it.
     *
     * @see docs/design.md SEC-7, SEC-29
     */
    case SystemAddressBlock = 'system.address.block';

    /**
     * Read the system settings. A secret shows only whether it is set.
     *
     * @see docs/design.md SEC-4
     */
    case SystemSettingView = 'system.setting.view';

    /**
     * Change a system setting.
     *
     * @see docs/design.md OPS-16, PRM-14
     */
    case SystemSettingManage = 'system.setting.manage';

    /**
     * Read the import runs and their comparisons.
     *
     * @see docs/design.md MIG-3
     */
    case SystemImportView = 'system.import.view';

    /**
     * Start an import run.
     *
     * @see docs/design.md MIG-2, MIG-3
     */
    case SystemImportRun = 'system.import.run';

    /**
     * See the queues given to a role the person has, take an item and add a note.
     *
     * @see docs/design.md QUE-1, QUE-2
     */
    case SystemQueueWork = 'system.queue.work';

    /**
     * Set which roles a queue is given to and where it posts.
     *
     * @see docs/design.md QUE-3, QUE-4
     */
    case SystemQueueManage = 'system.queue.manage';

    /**
     * State the address of the person a call is made for. It is the one permission a frontend's API key has. No
     * action asks for it: the server checks it on each call that states an address.
     *
     * @see docs/design.md API-17, SEC-54
     */
    case SystemCallerAddressState = 'system.callerAddress.state';

    // The agreements part.

    /**
     * Read the agreements a person has signed and which of them are current.
     *
     * @see docs/design.md AGR-2, AGR-3
     */
    case MembersAgreementView = 'members.agreement.view';

    /**
     * Sign an agreement for oneself, or for a child as their guardian.
     *
     * @see docs/design.md AGR-2, AGR-8
     */
    case MembersAgreementSign = 'members.agreement.sign';

    /**
     * Write an agreement, publish a new version of it and say who must sign it.
     *
     * @see docs/design.md AGR-1, MEM-12
     */
    case MembersAgreementManage = 'members.agreement.manage';

    /**
     * Record an agreement a person signed on paper against them, with its scan.
     *
     * @see docs/design.md AGR-2, AGR-7
     */
    case MembersAgreementRecordPaper = 'members.agreement.recordPaper';

    // The membership changes part.

    /**
     * Change a membership's plan or cancel it.
     *
     * @see docs/design.md MEM-7, MEM-9
     */
    case MembersMembershipChange = 'members.membership.change';

    /**
     * Add a person to a household's membership, or take one off.
     *
     * @see docs/design.md MEM-2
     */
    case MembersHouseholdManage = 'members.household.manage';

    /**
     * Read an invitation to take a place on a plan, and accept or decline it, from the link sent to the address
     * invited.
     *
     * @see docs/design.md MEM-2, D271
     */
    case MembersMembershipInvitationRespond = 'members.membershipInvitation.respond';

    // The joining part.

    /**
     * Join as oneself while signed in, or on a screen handed over to one.
     *
     * @see docs/design.md MEM-4
     */
    case MembersJoiningOwn = 'members.joining.own';

    /**
     * Approve or turn down a joining on a plan that needs approval.
     *
     * @see docs/design.md MEM-4
     */
    case MembersJoiningApprove = 'members.joining.approve';

    // The hand-overs part.

    /**
     * Start a hand-over, in which a person fills in their own forms on an admin's screen.
     *
     * @see docs/design.md ADM-10, SEC-33
     */
    case MembersHandOverStart = 'members.handOver.start';

    /**
     * Fill in one's own forms in a hand-over.
     *
     * @see docs/design.md ADM-10, SEC-33
     */
    case MembersHandOverUse = 'members.handOver.use';

    // The single-purpose links part.

    /**
     * End the token of the single-purpose link one has opened, and its session, whether or not the link names a
     * person.
     *
     * @see docs/design.md API-19, SEC-32
     */
    case MembersLinkTokenEnd = 'members.linkToken.end';

    // The directory part.

    /**
     * Define the fields a member may fill in on their profile and their directory entry.
     *
     * @see docs/design.md POR-9, DIR-1
     */
    case MembersProfileFieldManage = 'members.profileField.manage';

    /**
     * Choose whether one is in the directory and what it shows of one.
     *
     * @see docs/design.md DIR-1
     */
    case MembersDirectoryOwn = 'members.directory.own';

    /**
     * Search the member directory. Every person in good standing or in their grace period has it, and no API
     * key does.
     *
     * @see docs/design.md DIR-2
     */
    case MembersDirectorySearch = 'members.directory.search';

    /**
     * Keep a person's orientation photo, taken at orientation, in place of the one before. Apart, for a
     * person only. Nothing removes one. A role alone gives it.
     *
     * @see docs/design.md MEM-13, MEM-18
     */
    case MembersOrientationPhotoSet = 'members.orientationPhoto.set';

    // The services part.

    /**
     * Read a person's holdings of extra services.
     *
     * @see docs/design.md SVC-2, SVC-12
     */
    case MembersRecurringItemView = 'members.recurringItem.view';

    /**
     * List and search the holdings of extra services.
     *
     * @see docs/design.md SVC-7
     */
    case MembersRecurringItemList = 'members.recurringItem.list';

    /**
     * Take an extra service, or keep an included unit by paying for it.
     *
     * @see docs/design.md SVC-2, SVC-11
     */
    case MembersRecurringItemTake = 'members.recurringItem.take';

    /**
     * Assign a unit of an extra service to a person, end a holding or move it.
     *
     * @see docs/design.md SVC-8, SVC-12
     */
    case MembersRecurringItemAssign = 'members.recurringItem.assign';

    /**
     * Read the units of the extra services and who has each.
     *
     * @see docs/design.md SVC-12
     */
    case MembersItemUnitView = 'members.itemUnit.view';

    /**
     * Add, change or retire a unit of an extra service.
     *
     * @see docs/design.md SVC-1
     */
    case MembersItemUnitManage = 'members.itemUnit.manage';

    /**
     * Join the waitlist of an extra service: for oneself, or for the person one pays for.
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistJoin = 'members.itemWaitlist.join';

    /**
     * Read the entries on the waitlists of extra services: one's own, those of the person one pays for and
     * of one's household, or any for a role that sees people's accounts.
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistView = 'members.itemWaitlist.view';

    /**
     * Leave the waitlist of an extra service, which declines a unit offered: one's own, that of the person
     * one pays for, or any for a role that edits people's records.
     *
     * @see docs/design.md SVC-10
     */
    case MembersItemWaitlistLeave = 'members.itemWaitlist.leave';

    /**
     * Define an extra service and its price, change it or retire it.
     *
     * @see docs/design.md SVC-1
     */
    case MoneyItemManage = 'money.item.manage';

    // The ledger part.

    /**
     * List and search the invoices.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceList = 'money.invoice.list';

    /**
     * Read an invoice and its lines.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceView = 'money.invoice.view';

    /**
     * Create an invoice manually.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceRaise = 'money.invoice.raise';

    /**
     * Void or waive a line of an invoice, by a new row that names it.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoiceAdjust = 'money.invoice.adjust';

    /**
     * Pay an invoice with a saved method, one's own, or a member's after creating it.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyInvoicePay = 'money.invoice.pay';

    /**
     * List and search the payments.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyPaymentList = 'money.payment.list';

    /**
     * Read a payment and what it paid.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyPaymentView = 'money.payment.view';

    /**
     * Record a payment made outside the system, by cash or check.
     *
     * @see docs/design.md PAY-12
     */
    case MoneyPaymentRecordOutside = 'money.payment.recordOutside';

    /**
     * Pay a payer's credit back to them.
     *
     * @see docs/design.md PAY-5
     */
    case MoneyCreditPayOut = 'money.credit.payOut';

    // The payments part.

    /**
     * Read a payer's saved method, by its hints.
     *
     * @see docs/design.md PAY-3
     */
    case MoneyPaymentMethodView = 'money.paymentMethod.view';

    /**
     * Save a payment method, replace it or remove it.
     *
     * @see docs/design.md PAY-3, PAY-46
     */
    case MoneyPaymentMethodChange = 'money.paymentMethod.change';

    /**
     * Settle manually a charge that could not be settled, as the payment company's own records show it.
     *
     * @see docs/design.md PAY-16
     */
    case MoneyChargeSettleByHand = 'money.charge.settleByHand';

    // The billing part.

    /**
     * Read a payer's account: what is billed, when, and what is owed.
     *
     * @see docs/design.md PAY-32
     */
    case MoneyAccountView = 'money.account.view';

    /**
     * Read the billing runs and what each charged.
     *
     * @see docs/design.md PAY-33
     */
    case MoneyBillingView = 'money.billing.view';

    /**
     * Run the billing of one account now.
     *
     * @see docs/design.md PAY-33
     */
    case MoneyBillingRun = 'money.billing.run';

    // The recovery part.

    /**
     * List the cases of failed payments.
     *
     * @see docs/design.md PAY-22
     */
    case MoneyRecoveryList = 'money.recovery.list';

    /**
     * Read a case of a failed payment and its status.
     *
     * @see docs/design.md PAY-22
     */
    case MoneyRecoveryView = 'money.recovery.view';

    /**
     * Work a case of a failed payment: note it, try the charge again, extend its grace period.
     *
     * @see docs/design.md PAY-26
     */
    case MoneyRecoveryWork = 'money.recovery.work';

    /**
     * Close a case of a failed payment, and change the steps of the sequence.
     *
     * @see docs/design.md PAY-23
     */
    case MoneyRecoveryManage = 'money.recovery.manage';

    // The payment reports part.

    /**
     * Refund a payment, in whole or in part.
     *
     * @see docs/design.md PAY-10, PRM-14
     */
    case MoneyPaymentRefund = 'money.payment.refund';

    /**
     * Read the disputes a payment company reported.
     *
     * @see docs/design.md PAY-11
     */
    case MoneyDisputeView = 'money.dispute.view';

    /**
     * Answer a dispute and note it.
     *
     * @see docs/design.md PAY-11
     */
    case MoneyDisputeWork = 'money.dispute.work';

    // The pricing part.

    /**
     * Read the tax table: each tax, its rate and what it applies to.
     *
     * @see docs/design.md PAY-66
     */
    case MoneyTaxTableView = 'money.taxTable.view';

    /**
     * Add a tax or a rate to the tax table, or say what it applies to.
     *
     * @see docs/design.md PAY-66
     */
    case MoneyTaxTableManage = 'money.taxTable.manage';

    /**
     * Read the discount codes and their uses.
     *
     * @see docs/design.md PAY-17
     */
    case MoneyDiscountCodeView = 'money.discountCode.view';

    /**
     * Create a discount code, change its limits and its expiration.
     *
     * @see docs/design.md PAY-17
     */
    case MoneyDiscountCodeManage = 'money.discountCode.manage';

    // The donations part.

    /**
     * List and search the donations.
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationList = 'money.donation.list';

    /**
     * Read a donation, a recurring one included.
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationView = 'money.donation.view';

    /**
     * Stop one's own recurring donation.
     *
     * @see docs/design.md PAY-18
     */
    case MoneyDonationStop = 'money.donation.stop';

    // The legacy subscriptions part.

    /**
     * Read a legacy subscription a payment company runs for a member.
     *
     * @see docs/design.md PAY-52
     */
    case MoneyLegacySubscriptionView = 'money.legacySubscription.view';

    /**
     * Link a legacy subscription to its member, or end it.
     *
     * @see docs/design.md PAY-52, PAY-58
     */
    case MoneyLegacySubscriptionManage = 'money.legacySubscription.manage';

    /**
     * Read the payments that arrived for no member on record.
     *
     * @see docs/design.md PAY-54
     */
    case MoneyHeldPaymentView = 'money.heldPayment.view';

    /**
     * Give a payment that arrived for no member to the member it was for. Refunding such a payment instead
     * needs the permission to refund a payment, and is for a person only.
     *
     * @see docs/design.md PAY-54, PRM-14
     */
    case MoneyHeldPaymentAssign = 'money.heldPayment.assign';

    // The read-in part.

    /**
     * Read the sales a register or a payment company charged outside the system.
     *
     * @see docs/design.md PAY-61
     */
    case MoneyOutsideSaleView = 'money.outsideSale.view';

    /**
     * Read how what the payment companies report agrees with the ledger.
     *
     * @see docs/design.md PAY-14
     */
    case MoneyReconciliationView = 'money.reconciliation.view';

    /**
     * Read a payment company's reports now, and settle a difference.
     *
     * @see docs/design.md PAY-14
     */
    case MoneyReconciliationRun = 'money.reconciliation.run';

    /**
     * Export the ledger as a plain file for the books.
     *
     * @see docs/design.md PAY-15
     */
    case MoneyAccountingExport = 'money.accounting.export';

    // The billing switch part.

    /**
     * Read shadow billing, the matching of saved cards and which memberships are switched.
     *
     * @see docs/design.md MIG-15, MIG-13
     */
    case MoneySwitchView = 'money.switch.view';

    /**
     * Switch a membership's biller, or hand it back.
     *
     * @see docs/design.md MIG-14, MIG-16
     */
    case MoneySwitchManage = 'money.switch.manage';

    // The notifications part.

    /**
     * Read a person's choices of how they are told what.
     *
     * @see docs/design.md NTF-3
     */
    case MessagesPreferenceView = 'messages.preference.view';

    /**
     * Change one's own choices of how one is told what.
     *
     * @see docs/design.md NTF-3
     */
    case MessagesPreferenceChange = 'messages.preference.change';

    /**
     * Give one's consent to be sent texts.
     *
     * @see docs/design.md MSG-9
     */
    case MessagesTextConsentGive = 'messages.textConsent.give';

    /**
     * Withdraw a person's consent to be sent texts, one's own or, at a person's word, theirs.
     *
     * @see docs/design.md MSG-9
     */
    case MessagesTextConsentWithdraw = 'messages.textConsent.withdraw';

    // The mailing lists part.

    /**
     * Subscribe to a mailing list, or unsubscribe from one.
     *
     * @see docs/design.md MSG-5
     */
    case MessagesSubscriptionOwn = 'messages.subscription.own';

    /**
     * Read the mailing lists.
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListView = 'messages.list.view';

    /**
     * Read who is on a mailing list.
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListViewMembers = 'messages.list.viewMembers';

    /**
     * Create, change or retire a mailing list.
     *
     * @see docs/design.md MSG-3
     */
    case MessagesListManage = 'messages.list.manage';

    // The blasts part.

    /**
     * Read the blasts, written and sent.
     *
     * @see docs/design.md MSG-4
     */
    case MessagesBlastView = 'messages.blast.view';

    /**
     * Write a blast, preview it and send it to oneself as a test.
     *
     * @see docs/design.md MSG-4
     */
    case MessagesBlastWrite = 'messages.blast.write';

    /**
     * Send a blast. A role's holding of it can be limited to one mailing list.
     *
     * @see docs/design.md MSG-4, MSG-7, PRM-5
     */
    case MessagesBlastSend = 'messages.blast.send';

    // The channels part.

    /**
     * Read the automatic channels and who is in each.
     *
     * @see docs/design.md SLK-4
     */
    case MessagesChannelView = 'messages.channel.view';

    /**
     * Create, change or retire an automatic channel.
     *
     * @see docs/design.md SLK-4
     */
    case MessagesChannelManage = 'messages.channel.manage';

    // The pages part.

    /**
     * Read a document created for an audience one is in.
     *
     * @see docs/design.md CNT-1, CNT-2
     */
    case MessagesDocumentRead = 'messages.document.read';

    /**
     * Read every document, whatever its audience.
     *
     * @see docs/design.md CNT-1
     */
    case MessagesDocumentViewAll = 'messages.document.viewAll';

    /**
     * Write a document, give it its audience and its files, and retire it.
     *
     * @see docs/design.md CNT-1, CNT-4
     */
    case MessagesDocumentManage = 'messages.document.manage';

    // The reports part.

    /**
     * Run a report of the catalogue.
     *
     * @see docs/design.md REP-4
     */
    case ReportsReportRun = 'reports.report.run';

    /**
     * Keep one's own saved views of a report.
     *
     * @see docs/design.md REP-3
     */
    case ReportsSavedViewOwn = 'reports.savedView.own';

    /**
     * Schedule a report to be sent, and stop a schedule.
     *
     * @see docs/design.md REP-5
     */
    case ReportsScheduleManage = 'reports.schedule.manage';

    /**
     * Read the numbers to watch, each one count with its written definition. A number is shown only to a person
     * who may read everything it counts.
     *
     * @see docs/design.md REP-1, REP-6
     */
    case ReportsMetricView = 'reports.metric.view';

    // The checkout guard part.

    /**
     * Read the status of the checkout guard: attempts counted, and whether checkout is paused.
     *
     * @see docs/design.md SEC-12
     */
    case SystemCheckoutView = 'system.checkout.view';

    /**
     * Pause or restart checkout, and set when a challenge is asked.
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
     * @see docs/design.md API-13, API-17, SEC-54
     */
    case SystemSignInPass = 'system.signIn.pass';

    // The access part.

    /**
     * Ask the access check whether the person who showed a code may go in now. It is the one permission a
     * reader's API key needs, and one an API key may have. It is not marked as reading personal data, since an
     * answer names only the holder of the code shown, by a short name, and every check is recorded.
     *
     * @see docs/design.md ACC-8, ACC-14, PRM-14
     */
    case AccessCheckStart = 'access.check.start';

    // The printed codes part.

    /**
     * List a person's printed codes, the revoked ones included, but never a code itself.
     *
     * @see docs/design.md ACC-4
     */
    case AccessPrintedCodeView = 'access.printedCode.view';

    /**
     * Create a printed code for a person, and revoke one. For a person only: an API key cannot create a way in,
     * as it cannot create an API key.
     *
     * @see docs/design.md ACC-4, PRM-14
     */
    case AccessPrintedCodeManage = 'access.printedCode.manage';

    // The badges part.

    /**
     * Enroll a phone for one's own badge (ACC-26, PRM-14). A person's own alone, from a sign-in session:
     * no role gives it, no key holds it, and no link or hand-over reaches it. A personal token enrolls for
     * its own person, as its person may (API-18).
     */
    case AccessBadgeEnrollmentEnroll = 'access.badgeEnrollment.enroll';

    /** List a person's phones enrolled for the badge, the revoked ones included, but never a key (POR-5). */
    case AccessBadgeEnrollmentView = 'access.badgeEnrollment.view';

    /**
     * Revoke a phone enrolled for a person's badge (ACC-18, ACC-28, POR-5): a person their own, and a role
     * that carries it, apart from the levels, for anyone. It goes with unbinding a card, which the
     * membership role does for anyone (ACC-18, PRM-3). For a person only, as making a way in is.
     */
    case AccessBadgeEnrollmentRevoke = 'access.badgeEnrollment.revoke';

    // The access cards part.

    /**
     * List a person's access cards, the unassigned ones included, but never a card's number: a person
     * their own, and a role for anyone.
     *
     * @see docs/design.md ACC-6, ACC-18
     */
    case AccessAccessCardView = 'access.accessCard.view';

    /**
     * Assign an access card to a person, and replace one in the same step. It stands apart from the levels
     * and is for a person only, as making a way in is.
     *
     * @see docs/design.md ACC-6, ACC-18, PRM-3, PRM-14
     */
    case AccessAccessCardAssign = 'access.accessCard.assign';

    /**
     * Unassign an access card: a person their own lost card, and a role for anyone. It stands apart from
     * the levels and is for a person only.
     *
     * @see docs/design.md ACC-6, ACC-18, PRM-14
     */
    case AccessAccessCardUnassign = 'access.accessCard.unassign';

    // The hardware part.

    /**
     * See the hardware the organization has attached or placed, with each piece's heartbeat.
     *
     * @see docs/design.md D38
     */
    case AccessHardwareView = 'access.hardware.view';

    /**
     * Add hardware, set it up, change it, revoke it and retire it, and set what it shows and its demonstration.
     * For a person only: an API key cannot give hardware a way to get a key, as it cannot create an API key.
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
     * @see docs/design.md ACC-29, ACC-12, CERT-10
     */
    case AccessToolView = 'access.tool.view';

    /**
     * Add, change and retire a tool.
     *
     * @see docs/design.md ACC-29
     */
    case AccessToolManage = 'access.tool.manage';

    /**
     * See the areas that access is controlled to, with whether each is in service and the hardware located
     * there.
     *
     * @see docs/design.md ACC-29, ACC-12
     */
    case AccessAreaView = 'access.area.view';

    /**
     * Add, change, move inside another area and retire an area.
     *
     * @see docs/design.md ACC-29, D285
     */
    case AccessAreaManage = 'access.area.manage';

    /**
     * Take a tool or an area out of service with a reason, and return it to service.
     *
     * @see docs/design.md ACC-12, R598
     */
    case AccessOutOfServiceMark = 'access.outOfService.mark';
    // The events part.

    /**
     * Add, rename and retire the organization's own categories of event.
     *
     * @see docs/design.md EVT-29
     */
    case EventsCategoryManage = 'events.category.manage';

    /**
     * Read the courses, the reusable definitions of classes, with their defaults and age lines. A person
     * signed in has it for each course they can come to.
     *
     * @see docs/design.md EVT-1, AGE-4, EVT-17
     */
    case EventsCourseView = 'events.course.view';

    /**
     * Add, change and retire a course, with its default prices, duration, seats and age lines.
     *
     * @see docs/design.md EVT-1, AGE-4, PRM-13
     */
    case EventsCourseManage = 'events.course.manage';

    /**
     * Read the list of a course's instructors, the people who hold the certification it names for its
     * teachers. No relationship gives it: a person who reads a course as one who can come to it does not
     * read who teaches it here.
     *
     * @see docs/design.md CERT-11, EVT-17
     */
    case EventsCourseInstructorView = 'events.courseInstructor.view';

    /**
     * Mark a person on a course's list of instructors active or not active for it. An instructor marks
     * themselves for a course they teach, while their second factor is live.
     *
     * @see docs/design.md CERT-11, EVT-18
     */
    case EventsCourseInstructorManage = 'events.courseInstructor.manage';

    /**
     * Read the demand for a course: how many people want it, the days and times they asked for, its
     * waiting lists and its last classes, in numbers and never a name. A person on the course's list of
     * instructors reads the numbers of that course.
     *
     * @see docs/design.md EVT-20, REP-10
     */
    case EventsDemandView = 'events.demand.view';

    /**
     * Read every event as admins see it, drafts and private events included, with an online event's link.
     *
     * @see docs/design.md ADM-1, EVT-26
     */
    case EventsEventViewAll = 'events.event.viewAll';

    /**
     * Schedule, change, publish, move, cancel and repeat an event, and book an area for a private use.
     *
     * @see docs/design.md EVT-1, EVT-8, EVT-15, EVT-25, EVT-26
     */
    case EventsEventManage = 'events.event.manage';

    /**
     * Read a published event created for an audience one is in, as an event for members is for the members. No
     * role gives it: a person in the event's audience has it for that event.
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
     * @see docs/design.md EVT-11, POR-12, CERT-11
     */
    case EventsClassSchedule = 'events.class.schedule';

    // The registrations part.

    /**
     * Register oneself, or a child one is the guardian of, for an event. No role gives it.
     *
     * @see docs/design.md EVT-3, AGE-6
     */
    case EventsRegistrationRegister = 'events.registration.register';

    /**
     * Read one's own registrations for events, a child's, or those of the others on a family account where
     * one is an adult on it. No role gives it.
     *
     * @see docs/design.md POR-8, PRM-15, D142
     */
    case EventsRegistrationView = 'events.registration.view';

    /**
     * Cancel a registration for an event: one's own, or a child's, until the event starts; and every
     * registration for a role that manages events, as the events role does.
     *
     * @see docs/design.md EVT-7
     */
    case EventsRegistrationCancel = 'events.registration.cancel';

    /**
     * Send a new class pass for a registration, in place of a lost one: one's own, or a child's; and every
     * registration for a role that manages events.
     *
     * @see docs/design.md EVT-33, R57
     */
    case EventsRegistrationReissuePass = 'events.registration.reissuePass';

    /**
     * List who is registered for an event, with the status of each registration and whether the waiver is
     * signed.
     *
     * @see docs/design.md ADM-1
     */
    case EventsRegistrationViewAll = 'events.registration.viewAll';

    /**
     * See an event's roster: who is registered and their attendance. An instructor of the class holds it
     * for that class alone, and is given of each person only what taking attendance needs.
     *
     * @see docs/design.md EVT-9, EVT-11, PRM-15
     */
    case EventsRosterView = 'events.roster.view';

    /**
     * Register a person for an event as an admin, with a reason, at no charge or with an invoice left to pay.
     *
     * @see docs/design.md EVT-3
     */
    case EventsRegistrationManage = 'events.registration.manage';

    /**
     * Take attendance at a class: check people in, mark who completed, and submit attendance. An instructor
     * of the class holds it for that class alone.
     *
     * @see docs/design.md EVT-9, EVT-11, PRM-15
     */
    case EventsAttendanceTake = 'events.attendance.take';

    /**
     * Prove the address a registration's confirmation was sent to, by the button in that email. No role gives
     * it: only the token of that one link, for the registration it was issued for.
     *
     * @see docs/design.md EVT-4, SEC-32
     */
    case EventsRegistrationConfirmAddress = 'events.registration.confirmAddress';

    /**
     * Read a place on an event's waitlist: one's own, by its link, or every one for a role that manages events.
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistView = 'events.waitlist.view';

    /**
     * Leave an event's waitlist, which declines a seat offered: one's own, by its link, or any for a role that
     * manages events.
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistLeave = 'events.waitlist.leave';

    /**
     * Take a seat offered from an event's waitlist: one's own, by its link, or for a role that manages events.
     *
     * @see docs/design.md EVT-31
     */
    case EventsWaitlistAccept = 'events.waitlist.accept';

    // The calendar feeds part.

    /**
     * Make the secret address of one's own calendar feed, which stops the address before (EVT-14, API-23). A
     * person's own alone: no role gives it and no key holds it.
     */
    case EventsCalendarFeedManage = 'events.calendarFeed.manage';

    // The class requests part.

    /**
     * Ask for a course to be scheduled, or suggest a class that does not exist yet: one's own alone.
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestRequest = 'events.classRequest.request';

    /**
     * Read class requests: one's own, or every one for a role that sees events.
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestView = 'events.classRequest.view';

    /**
     * Change and withdraw class requests: one's own, or any for a role that runs events, which also puts a
     * suggestion under a course and closes a request with a reason.
     *
     * @see docs/design.md EVT-17
     */
    case EventsClassRequestManage = 'events.classRequest.manage';

    // The teaching offers part.

    /**
     * Offer to teach a course that needs a teacher, or a class of it with no instructor: one's own alone,
     * and only by one of the course's instructors.
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferOffer = 'events.teachingOffer.offer';

    /**
     * Read offers to teach: one's own, or every one for a role that sees events.
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferView = 'events.teachingOffer.view';

    /**
     * Withdraw one's own offers to teach: no role gives it, only the relationship `own`.
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferManage = 'events.teachingOffer.manage';

    /**
     * Accept or decline an offer to teach, beside what putting the instructor on the class itself asks:
     * given where managing events is, and for a person only, so a decided offer always names who decided
     * it.
     *
     * @see docs/design.md EVT-18
     */
    case EventsTeachingOfferDecide = 'events.teachingOffer.decide';

    // The instructor applications part.

    /**
     * Apply to teach a course that needs more instructors, to be evaluated by an admin: one's own alone.
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationApply = 'events.instructorApplication.apply';

    /**
     * Read instructor applications: one's own, or every one for a role that sees events.
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationView = 'events.instructorApplication.view';

    /**
     * Withdraw one's own instructor applications: no role gives it, only the relationship `own`.
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationManage = 'events.instructorApplication.manage';

    /**
     * Accept or decline an instructor application, beside what certifying the person to teach the course
     * itself asks: given where managing events is, and for a person only, so a decided application always
     * names who decided it.
     *
     * @see docs/design.md EVT-41
     */
    case EventsInstructorApplicationDecide = 'events.instructorApplication.decide';

    // The class change requests part.

    /**
     * Ask for a class one teaches to be moved or canceled, and withdraw one's own request: no role gives
     * it, only the relationship `instructor` over that one class, while the second factor is live.
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestMake = 'events.changeRequest.make';

    /**
     * Read the requests to move or cancel a class: every one, for a role that runs events, and their own
     * for an instructor of the class.
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestView = 'events.changeRequest.view';

    /**
     * Approve or decline a request to move or cancel a class, beside what the move or the cancel itself
     * asks: given where managing events is, and for a person only, so a decided request always names who
     * decided it.
     *
     * @see docs/design.md EVT-11
     */
    case EventsChangeRequestDecide = 'events.changeRequest.decide';

    // The no-shows part.

    /**
     * Read the blocks from registering that missed classes call for, each with its person, the no-show that
     * called for it and how it was decided.
     *
     * @see docs/design.md EVT-21
     */
    case EventsRegistrationBlockView = 'events.registrationBlock.view';

    /**
     * Approve, decline or end early a block from registering, and excuse a no-show or clear its excuse:
     * apart from the levels, and for a person only, so a decision always names who made it.
     *
     * @see docs/design.md EVT-21, PRM-3
     */
    case EventsRegistrationBlockDecide = 'events.registrationBlock.decide';

    /**
     * Appeal one's own no-show, or a child's one is the guardian of, once, while appeals of it are open. No
     * role gives it: the person, a guardian, or the token of the link the no-show's notice carries, for the
     * registration it was issued for.
     *
     * @see docs/design.md EVT-22, SEC-32
     */
    case EventsRegistrationAppealNoShow = 'events.registration.appealNoShow';

    // The closures part.

    /**
     * Read the closures the board declared, each with its period, its reason, its announcements and who
     * declared and lifted it.
     *
     * @see docs/design.md EVT-27
     */
    case EventsClosureView = 'events.closure.view';

    /**
     * Declare the organization closed for a period, canceling the events of it the board chooses or asking
     * their instructors to decide, and lift a closure: for a person only, so a closure always names who
     * declared it and who lifted it.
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
     * @see docs/design.md INS-2, POR-12
     */
    case EventsTimeEntryRecord = 'events.timeEntry.record';

    /**
     * Read when each instructor of a class really started and stopped each meeting: a role that sees
     * events, and the instructors of the class.
     *
     * @see docs/design.md INS-2
     */
    case EventsTimeEntryView = 'events.timeEntry.view';

    /**
     * Correct when an instructor started or stopped a meeting, with a reason, at any time: the manage level
     * of money, with a recent reauthentication, and for a person only.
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
     * @see docs/design.md EVT-40
     */
    case EventsWalkInCodeMake = 'events.walkInCode.make';

    // The instructor pay part.

    /**
     * Set or clear how the instructors of a course's classes, or of one class, are paid, and each
     * instructor's share of a class: apart from the levels, which the events role and the treasurer start
     * with, and for a person only.
     *
     * @see docs/design.md INS-3, PRM-2
     */
    case MoneyPayArrangementSet = 'money.payArrangement.set';

    /**
     * Read how the instructors of a course's classes, or of one class, are paid, with each instructor's
     * share of a class, and what instructors earned: a role that sees money, everyone's; a person, their
     * own earnings.
     *
     * @see docs/design.md INS-3, INS-4
     */
    case MoneyInstructorPayView = 'money.instructorPay.view';

    /**
     * Approve what an instructor earned for a class, or set the figure they are to have for it with a
     * reason: the manage level of money, with a recent reauthentication, and for a person only. The
     * treasurer approves and sets their own as anyone's.
     *
     * @see docs/design.md INS-5
     */
    case MoneyInstructorPayManage = 'money.instructorPay.manage';

    // The search part.

    /**
     * Search across the system for what one may read. It gives no record by itself: each type is searched only
     * for a person who may list it, and each result is read as that record's own page reads it. For a person
     * only, for their own search alone.
     *
     * @see docs/design.md ADM-13
     */
    case SystemSearchOwn = 'system.search.own';

    /**
     * Read the status of search: whether it is set up and working, and how much each group's index holds.
     *
     * @see docs/design.md R602
     */
    case SystemSearchView = 'system.search.view';

    /**
     * Rebuild the search index from the records, for one group or for all.
     *
     * @see docs/design.md R602
     */
    case SystemSearchManage = 'system.search.manage';

    // The activity part.

    /**
     * Read a person's activity, one list in time order. Each type of line needs its own permission as well. No
     * relationship gives it, so the list is an admin's.
     *
     * @see docs/design.md ADM-2, R525
     */
    case MembersActivityView = 'members.activity.view';

    /**
     * Read the access record: every scan at a door or a machine, with its answer and the key that asked.
     * Reading it asks a recent reauthentication as well.
     *
     * @see docs/design.md ACC-13, SEC-8
     */
    case AccessRecordView = 'access.record.view';

    // The identity checks part.

    /**
     * Record that a person's identity document was looked at in person: its type, by whom and when. Only a
     * person holds it, never a key. A role alone gives it.
     *
     * @see docs/design.md MEM-18
     */
    case MembersIdentityCheckRecord = 'members.identityCheck.record';

    /**
     * List the identity checks recorded for a person, a person their own: each one's type, who checked
     * and when.
     *
     * @see docs/design.md MEM-18
     */
    case MembersIdentityCheckView = 'members.identityCheck.view';

    // The certifications part.

    /**
     * See the certifications as an admin defines them: each one's figures, the course that grants it and
     * the one that refreshes it, and the area it is managed from. A holding limited to an area reaches the
     * certifications managed from it and every area inside it; one limited to a course, those that course
     * grants or refreshes.
     *
     * @see docs/design.md CERT-1, PRM-5
     */
    case CertificationsCertificationView = 'certifications.certification.view';

    /**
     * Define a certification, change it and delete it. A holding limited to an area reaches the
     * certifications managed from it and every area inside it.
     *
     * @see docs/design.md CERT-1, CERT-6, CERT-7
     */
    case CertificationsCertificationManage = 'certifications.certification.manage';

    /**
     * See who holds a certification, where each holding stands and every grant of it. A person sees their
     * own, and an adult of a household those of its people (D142).
     *
     * @see docs/design.md CERT-6, CERT-10, CERT-13
     */
    case CertificationsHoldingView = 'certifications.holding.view';

    /**
     * Grant a certification by hand, after a one-to-one check, with a note: a first grant, or a renewal
     * where the certification may be renewed by a new grant. It asks a recent reauthentication.
     *
     * @see docs/design.md CERT-4, CERT-7, SEC-59
     */
    case CertificationsHoldingGrant = 'certifications.holding.grant';

    /**
     * Revoke a person's certification at once, with a reason.
     *
     * @see docs/design.md CERT-9
     */
    case CertificationsHoldingRevoke = 'certifications.holding.revoke';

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
            self::MembersSecondFactorReset => Area::Members,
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
            self::MembersOrientationPhotoSet => Area::Members,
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
            // The printed codes part.
            self::AccessPrintedCodeView,
            self::AccessPrintedCodeManage,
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
            self::EventsClassSchedule => Area::Events,
            // The registrations part.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationCancel,
            self::EventsRegistrationReissuePass,
            self::EventsRegistrationViewAll,
            self::EventsRosterView,
            self::EventsRegistrationManage,
            self::EventsAttendanceTake,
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
            self::MoneyInstructorPayManage => Area::Money,
            // The search part.
            self::SystemSearchOwn,
            self::SystemSearchView,
            self::SystemSearchManage => Area::System,
            // The activity part.
            self::MembersActivityView => Area::Members,
            self::AccessRecordView => Area::Access,
            // The identity checks part.
            self::MembersIdentityCheckRecord,
            self::MembersIdentityCheckView => Area::Members,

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
            self::MembersOrientationPhotoSet => null,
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
            // The printed codes part.
            self::AccessPrintedCodeView => Level::View,
            self::AccessPrintedCodeManage => Level::Manage,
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
            // The registrations part: a person registers, reads and cancels their own through a
            // relationship alone; a role that manages events cancels every registration.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationConfirmAddress => Level::None,
            self::EventsRegistrationViewAll,
            self::EventsRosterView,
            self::EventsWaitlistView => Level::View,
            self::EventsRegistrationCancel,
            self::EventsRegistrationReissuePass,
            self::EventsRegistrationManage,
            self::EventsWaitlistLeave,
            self::EventsWaitlistAccept => Level::Manage,
            self::EventsAttendanceTake => Level::Edit,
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
            // The search part.
            self::SystemSearchOwn => Level::None,
            self::SystemSearchView => Level::View,
            self::SystemSearchManage => Level::Manage,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => Level::View,
            // The identity checks part.
            self::MembersIdentityCheckRecord => Level::Edit,
            self::MembersIdentityCheckView => Level::View,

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
            self::MessagesRecordView,
            self::SystemRoleView => [Relationship::Own],
            self::MembersPersonUpdate => [Relationship::Own, Relationship::Guardian],
            self::MembersMembershipView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::MembersPersonView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::Guardian],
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
            // The reports part.
            self::ReportsSavedViewOwn => [Relationship::Own],
            // The access part: no relationship gives the check.
            self::AccessCheckStart => [],
            // The printed codes part: a person neither lists nor makes their own.
            self::AccessPrintedCodeView,
            self::AccessPrintedCodeManage => [],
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
            self::EventsAttendanceTake => [Relationship::Instructor],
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
            self::MoneyInstructorPayView => [Relationship::Own],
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
            // keeping an orientation photo, is given by a role alone.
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
            // The printed codes part: listing reads whose codes they are.
            self::AccessPrintedCodeView => true,
            self::AccessPrintedCodeManage => false,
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
            // The identity checks part: listing reads whose checks they are; recording reads nothing.
            self::MembersIdentityCheckView => true,
            self::MembersIdentityCheckRecord => false,
            // The registrations part: a registration names its person, and so does the roster attendance is
            // taken on.
            self::EventsRegistrationView,
            self::EventsRegistrationViewAll,
            self::EventsAttendanceTake,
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
     * relationship to a record (DIR-2, R190). A key holds none of these: each is for a person only.
     */
    public function heldInGoodStanding(): bool
    {
        return match ($this) {
            self::MembersDirectorySearch => true,
            // The access part.
            self::AccessCheckStart => false,
            // The printed codes part.
            self::AccessPrintedCodeView,
            self::AccessPrintedCodeManage => false,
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
            // The printed codes part.
            self::AccessPrintedCodeView,
            self::AccessPrintedCodeManage => [],
            // The badges part.
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentView,
            self::AccessBadgeEnrollmentRevoke => [],
            // The access cards part.
            self::AccessAccessCardView,
            self::AccessAccessCardAssign,
            self::AccessAccessCardUnassign => [],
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

    /**
     * Whether only a person may hold the permission, and never a key alone (PRM-12, PRM-14): signing in, a
     * person's own second factor and suspension, the powers over the system itself, and the acts that move
     * money or read many people at once (R189). Every case has an arm and none is answered by default, so a
     * permission added to the catalogue is not one a key may hold until its arm says so.
     */
    public function personOnly(): bool
    {
        return match ($this) {
            self::MembersPersonMergeWithSignIn,
            self::MembersPersonSuspend,
            self::MembersSignInOwn,
            self::MembersSignInAddressChangeForAnother,
            self::MembersSecondFactorReset,
            self::SystemGlobalAdmin,
            self::SystemClientManage,
            self::SystemIntegrationKeyManage,
            self::SystemPluginManage,
            self::SystemPluginChangeKeys,
            self::SystemWebhookSubscriptionManage,
            self::SystemJobSchedule,
            self::SystemAddressBlock,
            self::SystemSettingManage,
            self::SystemQueueWork => true,
            self::MembersPersonList,
            self::MembersPersonView,
            self::MembersPersonViewAge,
            self::MembersPersonCreate,
            self::MembersPersonUpdate,
            self::MembersPersonCorrect,
            self::MembersPersonMerge,
            self::MembersPersonRefresh,
            self::MembersGuardianManage,
            self::MembersMembershipList,
            self::MembersMembershipView,
            self::MembersMembershipAssign,
            self::MembersPlanView,
            self::MoneyPlanManage,
            self::MessagesNotificationView,
            self::MessagesNotificationManage,
            self::MessagesRecordView,
            self::MessagesChatAccountTie,
            self::ReportsPersonalDataExport,
            self::SystemRoleView,
            self::SystemClientView,
            self::SystemIntegrationKeyView,
            self::SystemPluginView,
            self::SystemPluginPageView,
            self::SystemWebhookSubscriptionView,
            self::SystemWebhookDeliveryView,
            self::SystemWebhookDeliveryReplay,
            self::SystemIncomingWebhookView,
            self::SystemIncomingWebhookReplay,
            self::SystemJobView,
            self::SystemJobRetry,
            self::SystemAuditView,
            self::SystemLogView,
            self::SystemBackupView,
            self::SystemRateLimitView,
            self::SystemSettingView,
            self::SystemImportView,
            self::SystemImportRun,
            self::SystemQueueManage,
            self::SystemCallerAddressState => false,
            // The agreements part: a signature is a person's own act, so no key signs.
            self::MembersAgreementSign => true,
            self::MembersAgreementView,
            self::MembersAgreementManage,
            self::MembersAgreementRecordPaper => false,
            // The membership changes part.
            self::MembersMembershipChange => false,
            // Who is on a plan is the payer's to change, or an admin's who signs in, and an answer to an
            // invitation is the person's own, so no key does either.
            self::MembersHouseholdManage,
            self::MembersMembershipInvitationRespond => true,
            // The joining part.
            self::MembersJoiningOwn,
            self::MembersJoiningApprove => false,
            // The hand-overs part.
            self::MembersHandOverStart,
            self::MembersHandOverUse => false,
            // The single-purpose links part: a link's token alone ends its own session, never a key.
            self::MembersLinkTokenEnd => true,
            // The directory part.
            self::MembersDirectorySearch => true,
            self::MembersProfileFieldManage,
            self::MembersDirectoryOwn => false,
            // The orientation photo is taken by a person who met the member, never by a key.
            self::MembersOrientationPhotoSet => true,
            // The services part.
            self::MembersRecurringItemView,
            self::MembersRecurringItemList,
            self::MembersRecurringItemTake,
            self::MembersRecurringItemAssign,
            self::MembersItemUnitView,
            self::MembersItemUnitManage,
            self::MembersItemWaitlistJoin,
            self::MembersItemWaitlistView,
            self::MembersItemWaitlistLeave,
            self::MoneyItemManage => false,
            // The ledger part.
            // Charging an invoice to a saved method: a payer pays their own and an admin charges one (D197),
            // and a key alone never charges a payer's method.
            self::MoneyCreditPayOut,
            self::MoneyInvoicePay => true,
            self::MoneyInvoiceList,
            self::MoneyInvoiceView,
            self::MoneyInvoiceRaise,
            self::MoneyInvoiceAdjust,
            self::MoneyPaymentList,
            self::MoneyPaymentView,
            self::MoneyPaymentRecordOutside => false,
            // The payments part: changing a saved method is a payer's own act or an admin's, and a key alone
            // never saves, replaces or ends a person's card.
            self::MoneyPaymentMethodChange => true,
            self::MoneyPaymentMethodView => false,
            // Settling a charge by hand records money taken or not on an admin's word, which a key never gives.
            self::MoneyChargeSettleByHand => true,
            // The billing part.
            self::MoneyAccountView,
            self::MoneyBillingView,
            self::MoneyBillingRun => false,
            // The recovery part.
            self::MoneyRecoveryList,
            self::MoneyRecoveryView,
            self::MoneyRecoveryWork,
            self::MoneyRecoveryManage => false,
            // The payment reports part.
            self::MoneyPaymentRefund => true,
            self::MoneyDisputeView,
            self::MoneyDisputeWork => false,
            // The pricing part.
            self::MoneyTaxTableManage => true,
            self::MoneyTaxTableView,
            self::MoneyDiscountCodeView,
            self::MoneyDiscountCodeManage => false,
            // The donations part.
            self::MoneyDonationList,
            self::MoneyDonationView,
            self::MoneyDonationStop => false,
            // The legacy subscriptions part.
            self::MoneyLegacySubscriptionView,
            self::MoneyLegacySubscriptionManage,
            self::MoneyHeldPaymentView,
            self::MoneyHeldPaymentAssign => false,
            // The read-in part.
            self::MoneyOutsideSaleView,
            self::MoneyReconciliationView,
            self::MoneyReconciliationRun,
            self::MoneyAccountingExport => false,
            // The billing switch part.
            self::MoneySwitchManage => true,
            self::MoneySwitchView => false,
            // The notifications part.
            self::MessagesPreferenceView,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentGive,
            self::MessagesTextConsentWithdraw => false,
            // The mailing lists part.
            self::MessagesSubscriptionOwn,
            self::MessagesListView,
            self::MessagesListViewMembers,
            self::MessagesListManage => false,
            // The blasts part.
            self::MessagesBlastView,
            self::MessagesBlastWrite,
            self::MessagesBlastSend => false,
            // The channels part.
            self::MessagesChannelView,
            self::MessagesChannelManage => false,
            // The pages part.
            self::MessagesDocumentRead,
            self::MessagesDocumentViewAll,
            self::MessagesDocumentManage => false,
            // The reports part: a saved view is one person's own, so no key holds it, and none reaches
            // every person's views.
            self::ReportsSavedViewOwn => true,
            self::ReportsReportRun,
            self::ReportsScheduleManage,
            self::ReportsMetricView => false,
            // The checkout guard part.
            self::SystemCheckoutView,
            self::SystemCheckoutManage => false,
            // Signing in on a frontend.
            self::SystemSignInPass => false,
            // The access part: the check is the one a reader's key holds.
            self::AccessCheckStart => false,
            // The printed codes part: making a way in is not for a key, as making a key is not.
            self::AccessPrintedCodeManage => true,
            self::AccessPrintedCodeView => false,
            // The badges part: enrolling a phone is a person's own act, and revoking one changes who may
            // come in, so neither is for a key.
            self::AccessBadgeEnrollmentEnroll,
            self::AccessBadgeEnrollmentRevoke => true,
            self::AccessBadgeEnrollmentView => false,
            // The access cards part: assigning or unassigning a card changes who may come in, so neither is
            // for a key.
            self::AccessAccessCardAssign,
            self::AccessAccessCardUnassign => true,
            self::AccessAccessCardView => false,
            // The hardware part: making a way for hardware to get a key is not for a key.
            self::AccessHardwareManage => true,
            self::AccessHardwareView => false,
            // The tools and areas part: none makes a way in or reads people.
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
            // The events part.
            self::EventsCategoryManage,
            self::EventsCourseView,
            self::EventsCourseManage,
            self::EventsCourseInstructorView,
            self::EventsCourseInstructorManage,
            self::EventsDemandView,
            self::EventsEventViewAll,
            self::EventsEventManage,
            self::EventsEventRead => false,
            // Scheduling makes its caller the class's instructor, which a key alone never is.
            self::EventsClassSchedule => true,
            // The registrations part.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationCancel,
            self::EventsRegistrationReissuePass,
            self::EventsRegistrationViewAll,
            self::EventsRegistrationManage,
            self::EventsRegistrationConfirmAddress,
            self::EventsWaitlistView,
            self::EventsWaitlistLeave,
            self::EventsWaitlistAccept => false,
            // Reading a class's roster and taking its attendance read the people on it by name and photo,
            // which a key alone never does.
            self::EventsRosterView,
            self::EventsAttendanceTake => true,
            // The calendar feeds part: the address is a credential of the person's own, so no key makes one.
            self::EventsCalendarFeedManage => true,
            // The class requests part.
            self::EventsClassRequestRequest,
            self::EventsClassRequestView,
            self::EventsClassRequestManage => false,
            // The teaching offers part: an offer is an instructor's own, so no key makes or withdraws one, and
            // a decision names the person who made it, so no key accepts or declines one; a key may read them.
            self::EventsTeachingOfferOffer,
            self::EventsTeachingOfferManage,
            self::EventsTeachingOfferDecide => true,
            self::EventsTeachingOfferView => false,
            self::EventsInstructorApplicationApply,
            self::EventsInstructorApplicationManage,
            self::EventsInstructorApplicationDecide => true,
            self::EventsInstructorApplicationView => false,
            // The class change requests part: asking is an instructor's own, so no key asks, and a decision
            // names the person who made it, so no key decides; a key may read them.
            self::EventsChangeRequestMake,
            self::EventsChangeRequestDecide => true,
            self::EventsChangeRequestView => false,
            // The no-shows part: a decision names the person who made it, so no key decides; a key may read.
            self::EventsRegistrationBlockDecide => true,
            self::EventsRegistrationBlockView => false,
            // An appeal is the person's own, and a key alone, which calls for nobody, makes none.
            self::EventsRegistrationAppealNoShow => false,
            // The closures part: declaring cancels classes and gives their money back, and a closure names
            // who declared and lifted it, so no key does either; a key may read them.
            self::EventsClosureDeclare => true,
            self::EventsClosureView => false,
            // The time entries part: a press is the instructor's own and a correction names who made it, so
            // no key does either; a key may read them.
            self::EventsTimeEntryRecord,
            self::MoneyTimeEntryCorrect => true,
            self::EventsTimeEntryView => false,
            // The event walk-ins part: letting a person in is the instructor's own call, so no key makes a code.
            self::EventsWalkInCodeMake => true,
            // The instructor pay part: setting decides what a person is paid, which a key alone never does;
            // a key may read it.
            self::MoneyPayArrangementSet => true,
            self::MoneyInstructorPayView => false,
            // Approving decides what a person is paid, which a key never does.
            self::MoneyInstructorPayManage => true,
            // The search part: a search is one person's own, so no key searches; a key may read and order the copy.
            self::SystemSearchOwn => true,
            self::SystemSearchView,
            self::SystemSearchManage => false,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => false,
            // The identity checks part: a check is recorded by a person who saw the document, never by a key.
            self::MembersIdentityCheckRecord => true,
            self::MembersIdentityCheckView => false,

            // The certifications part: granting and revoking change who may use a tool, which a key alone
            // never does.
            self::CertificationsHoldingGrant,
            self::CertificationsHoldingRevoke => true,
            self::CertificationsCertificationView,
            self::CertificationsCertificationManage,
            self::CertificationsHoldingView => false,
        };
    }
}
