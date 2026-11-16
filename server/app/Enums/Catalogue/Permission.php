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

    /** Read one person's record, as far as each field's visibility class allows. */
    case MembersPersonView = 'members.person.view';

    /**
     * See a person's date of birth (SEC-6). No operation requires it. The visibility class age names it.
     */
    case MembersPersonViewAge = 'members.person.viewAge';

    /** Start a new person's record. */
    case MembersPersonCreate = 'members.person.create';

    /** Change a person's contact details and emergency contact. */
    case MembersPersonUpdate = 'members.person.update';

    /** Change a person's name or date of birth. */
    case MembersPersonCorrect = 'members.person.correct';

    /** Merge two records where neither has a sign-in (MEM-14). */
    case MembersPersonMerge = 'members.person.merge';

    /** Merge two records where either has a sign-in (MEM-14, PRM-2). */
    case MembersPersonMergeWithSignIn = 'members.person.mergeWithSignIn';

    /** Suspend or reinstate a person (MEM-10, PRM-2). */
    case MembersPersonSuspend = 'members.person.suspend';

    /** Bring one person's record up to date from the import source on the spot (MIG-29). */
    case MembersPersonRefresh = 'members.person.refresh';

    /** Add or remove a guardian on a person's record (AGE-8). */
    case MembersGuardianManage = 'members.guardian.manage';

    /** List and search memberships. */
    case MembersMembershipList = 'members.membership.list';

    /** Read a person's memberships, their standing and their household. */
    case MembersMembershipView = 'members.membership.view';

    /** Assign a membership without charge (MEM-11). */
    case MembersMembershipAssign = 'members.membership.assign';

    /** Read the plans. */
    case MembersPlanView = 'members.plan.view';

    /**
     * Read and end one's own tokens and sign-in sessions, make and revoke one's own personal tokens, and
     * ask for a reauthentication (SEC-21, API-18, SEC-59).
     */
    case MembersSignInOwn = 'members.signIn.own';

    /** Change another person's sign-in address, after checking a photo ID (MEM-21, PRM-2). */
    case MembersSignInAddressChangeForAnother = 'members.signInAddress.changeForAnother';

    /** Reset a person's second factor (SEC-61, PRM-2). */
    case MembersSecondFactorReset = 'members.secondFactor.reset';

    /** Create a plan, and change a plan and its price (MEM-3, PRM-2). */
    case MoneyPlanManage = 'money.plan.manage';

    /** Read the catalogue of notifications (NTF-1). */
    case MessagesNotificationView = 'messages.notification.view';

    /**
     * Edit a notification's wording and the shared places it is sent to, preview it and send oneself a
     * test (NTF-1, SLK-5).
     */
    case MessagesNotificationManage = 'messages.notification.manage';

    /** Read the record of the messages sent to a person (MSG-8). */
    case MessagesRecordView = 'messages.record.view';

    /** Tie a person to their account at a chat transport by hand, or untie it (SLK-2). */
    case MessagesChatAccountTie = 'messages.chatAccount.tie';

    /**
     * Export personal data, by any path (REP-7, PRM-2). No operation requires it by itself. Marking a
     * webhook as carrying personal data, and making a key that reads personal data, ask for it (INT-8,
     * PRM-12).
     */
    case ReportsPersonalDataExport = 'reports.personalData.export';

    /**
     * The global admin permission. Give, change or end a person's role, and create, change or retire a
     * role and what it may do (PRM-7, D141).
     */
    case SystemGlobalAdmin = 'system.globalAdmin';

    /** Read the roles, who holds each, and what a person may do and which role gives it (PRM-8). */
    case SystemRoleView = 'system.role.view';

    /** Read the registered clients (API-14). */
    case SystemClientView = 'system.client.view';

    /** Register, change or remove a client (API-14). */
    case SystemClientManage = 'system.client.manage';

    /** Read the integration keys and the health of each (INT-14). */
    case SystemIntegrationKeyView = 'system.integrationKey.view';

    /** Make, change, replace or revoke an integration key (API-22, PRM-12). */
    case SystemIntegrationKeyManage = 'system.integrationKey.manage';

    /** Read the installed plugins and their recent faults (ADM-4). */
    case SystemPluginView = 'system.plugin.view';

    /**
     * Open the list of plugins and a plugin's page (INT-6, R575). It shows nothing by itself: each section
     * of the page asks its own permission besides, and a plugin of which the caller may be shown no
     * section is not found.
     */
    case SystemPluginPageView = 'system.pluginPage.view';

    /** Change a plugin's state and run its test (INT-15, SEC-25). */
    case SystemPluginManage = 'system.plugin.manage';

    /** Change a plugin's keys and settings (INT-6, PRM-2). */
    case SystemPluginChangeKeys = 'system.plugin.changeKeys';

    /** Read the outgoing webhook subscriptions (INT-8). */
    case SystemWebhookSubscriptionView = 'system.webhookSubscription.view';

    /** Add, change or remove an outgoing webhook subscription (INT-8). */
    case SystemWebhookSubscriptionManage = 'system.webhookSubscription.manage';

    /** Read the delivery log of outgoing webhooks (INT-8). */
    case SystemWebhookDeliveryView = 'system.webhookDelivery.view';

    /** Send an outgoing webhook delivery again (INT-8). */
    case SystemWebhookDeliveryReplay = 'system.webhookDelivery.replay';

    /** Read the log of incoming webhooks, stored messages included (INT-9). */
    case SystemIncomingWebhookView = 'system.incomingWebhook.view';

    /** Process a stored incoming webhook again, or give up one that failed (OPS-13, R213). */
    case SystemIncomingWebhookReplay = 'system.incomingWebhook.replay';

    /** Read the scheduled jobs, their runs and the job queue (OPS-4, OPS-12). */
    case SystemJobView = 'system.job.view';

    /** Schedule a job, or remove one a person scheduled (OPS-12). */
    case SystemJobSchedule = 'system.job.schedule';

    /** Try a failed item of the job queue again. */
    case SystemJobRetry = 'system.job.retry';

    /** Read the audit trail (AUD-7). */
    case SystemAuditView = 'system.audit.view';

    /** Search the logs (LOG-4). */
    case SystemLogView = 'system.log.view';

    /** See the last good backup and the last tested restore, and whether the backup is stale (OPS-36). */
    case SystemBackupView = 'system.backup.view';

    /** See what is being limited, and the blocked addresses (SEC-7). */
    case SystemRateLimitView = 'system.rateLimit.view';

    /** Block an address or a range, or lift a block (SEC-7, SEC-29). */
    case SystemAddressBlock = 'system.address.block';

    /** Read the system settings. A secret shows only whether it is set (SEC-4). */
    case SystemSettingView = 'system.setting.view';

    /** Change a system setting (OPS-16, PRM-14). */
    case SystemSettingManage = 'system.setting.manage';

    /** Read the import runs and their comparisons (MIG-3). */
    case SystemImportView = 'system.import.view';

    /** Start an import run (MIG-2, MIG-3). */
    case SystemImportRun = 'system.import.run';

    /** See the queues given to a role the caller holds, take an item and add a note (QUE-1, QUE-2). */
    case SystemQueueWork = 'system.queue.work';

    /** Set which roles a queue is given to and where it posts (QUE-3, QUE-4). */
    case SystemQueueManage = 'system.queue.manage';

    /**
     * State the address of the person a call is made for. The one permission a frontend's key holds
     * (API-17, SEC-54). No operation requires it. The API layer reads it.
     */
    case SystemCallerAddressState = 'system.callerAddress.state';

    // The agreements part.

    /** Read the agreements a person has signed and which of them are current (AGR-2, AGR-3). */
    case MembersAgreementView = 'members.agreement.view';

    /** Sign an agreement for oneself, or for a child as their guardian (AGR-2, AGR-8). */
    case MembersAgreementSign = 'members.agreement.sign';

    /** Write an agreement, publish a new version of it and say who must sign it (AGR-1, MEM-12). */
    case MembersAgreementManage = 'members.agreement.manage';

    // The membership changes part.

    /** Change a membership's plan or cancel it (MEM-7, MEM-9). */
    case MembersMembershipChange = 'members.membership.change';

    /** Add a person to a household's membership, or take one off (MEM-2). */
    case MembersHouseholdManage = 'members.household.manage';

    // The joining part.

    /** Join as oneself while signed in, or on a screen handed over to one (MEM-4). */
    case MembersJoiningOwn = 'members.joining.own';

    /** Approve or turn down a joining on a plan that needs approval (MEM-4). */
    case MembersJoiningApprove = 'members.joining.approve';

    // The claims part.

    /** Read who has claimed the record the move brought, and who has not (MIG-4). */
    case MembersClaimView = 'members.claim.view';

    /** Send a person the link that claims the record the move brought (MIG-4). */
    case MembersClaimInvite = 'members.claim.invite';

    // The hand-overs part.

    /** Start a hand-over, in which a person fills in their own forms on an admin's screen (ADM-10, SEC-33). */
    case MembersHandOverStart = 'members.handOver.start';

    /** Fill in one's own forms in a hand-over (ADM-10, SEC-33). */
    case MembersHandOverUse = 'members.handOver.use';

    // The single-purpose links part.

    /**
     * End the single-purpose link's token one holds, and its session, whether or not the link names a
     * person (API-19, SEC-32).
     */
    case MembersLinkTokenEnd = 'members.linkToken.end';

    // The directory part.

    /** Define the fields a member may fill in on their profile and their directory entry (POR-9, DIR-1). */
    case MembersProfileFieldManage = 'members.profileField.manage';

    /** Choose whether one is in the directory and what it shows of one (DIR-1). */
    case MembersDirectoryOwn = 'members.directory.own';

    /** Search the member directory. Held by every person in good standing or grace, and by no key (DIR-2). */
    case MembersDirectorySearch = 'members.directory.search';

    // The services part.

    /** Read a person's holdings of extra services (SVC-2, SVC-12). */
    case MembersServiceHoldingView = 'members.serviceHolding.view';

    /** List and search the holdings of extra services (SVC-7). */
    case MembersServiceHoldingList = 'members.serviceHolding.list';

    /** Take an extra service, or keep an included unit by paying for it (SVC-2, SVC-11). */
    case MembersServiceHoldingTake = 'members.serviceHolding.take';

    /** Give a person a unit of an extra service, end a holding or move it (SVC-8, SVC-12). */
    case MembersServiceHoldingAssign = 'members.serviceHolding.assign';

    /** Read the units of the extra services and who holds each (SVC-12). */
    case MembersServiceUnitView = 'members.serviceUnit.view';

    /** Add, change or retire a unit of an extra service (SVC-1). */
    case MembersServiceUnitManage = 'members.serviceUnit.manage';

    /** Define an extra service and its price, change it or retire it (SVC-1). */
    case MoneyServiceManage = 'money.service.manage';

    // The ledger part.

    /** List and search the invoices (PAY-5). */
    case MoneyInvoiceList = 'money.invoice.list';

    /** Read an invoice and its lines (PAY-5). */
    case MoneyInvoiceView = 'money.invoice.view';

    /** Raise an invoice by hand (PAY-5). */
    case MoneyInvoiceRaise = 'money.invoice.raise';

    /** Void or waive a line of an invoice, by a new row that names it (PAY-5). */
    case MoneyInvoiceAdjust = 'money.invoice.adjust';

    /** Pay an invoice with a saved method, one's own, or a member's after raising it (PAY-5). */
    case MoneyInvoicePay = 'money.invoice.pay';

    /** List and search the payments (PAY-5). */
    case MoneyPaymentList = 'money.payment.list';

    /** Read a payment and what it paid (PAY-5). */
    case MoneyPaymentView = 'money.payment.view';

    /** Record a payment made outside the system, by cash or check (PAY-12). */
    case MoneyPaymentRecordOutside = 'money.payment.recordOutside';

    /** Pay a payer's credit back to them (PAY-5). */
    case MoneyCreditPayOut = 'money.credit.payOut';

    // The payments part.

    /** Read a payer's saved method, by its hints (PAY-3). */
    case MoneyPaymentMethodView = 'money.paymentMethod.view';

    /** Save a payment method, replace it or remove it (PAY-3, PAY-46). */
    case MoneyPaymentMethodChange = 'money.paymentMethod.change';

    /** Settle by hand a charge that could not be settled, as the payment company's own records show it (PAY-16). */
    case MoneyChargeSettleByHand = 'money.charge.settleByHand';

    // The billing part.

    /** Read a payer's account: what is billed, when, and what is owed (PAY-32). */
    case MoneyAccountView = 'money.account.view';

    /** Read the billing runs and what each charged (PAY-33). */
    case MoneyBillingView = 'money.billing.view';

    /** Run the billing of one account now (PAY-33). */
    case MoneyBillingRun = 'money.billing.run';

    // The recovery part.

    /** List the cases of failed payments and the requests to save a method (PAY-22). */
    case MoneyRecoveryList = 'money.recovery.list';

    /** Read a case of a failed payment and where it stands (PAY-22). */
    case MoneyRecoveryView = 'money.recovery.view';

    /** Work a case of a failed payment: note it, try the charge again, extend its grace (PAY-26). */
    case MoneyRecoveryWork = 'money.recovery.work';

    /** Close a case of a failed payment, and change the steps of the sequence (PAY-23). */
    case MoneyRecoveryManage = 'money.recovery.manage';

    // The payment reports part.

    /** Refund a payment, in whole or in part (PAY-10, PRM-14). */
    case MoneyPaymentRefund = 'money.payment.refund';

    /** Read the disputes a payment company reported (PAY-11). */
    case MoneyDisputeView = 'money.dispute.view';

    /** Answer a dispute and note it (PAY-11). */
    case MoneyDisputeWork = 'money.dispute.work';

    // The pricing part.

    /** Read the tax table: each tax, its rate and what it applies to (PAY-66). */
    case MoneyTaxTableView = 'money.taxTable.view';

    /** Add a tax or a rate to the tax table, or say what it applies to (PAY-66). */
    case MoneyTaxTableManage = 'money.taxTable.manage';

    /** Read the discount codes and their uses (PAY-17). */
    case MoneyDiscountCodeView = 'money.discountCode.view';

    /** Make a discount code, change its limits and its end (PAY-17). */
    case MoneyDiscountCodeManage = 'money.discountCode.manage';

    // The donations part.

    /** List and search the donations (PAY-18). */
    case MoneyDonationList = 'money.donation.list';

    /** Read a donation, a recurring one included (PAY-18). */
    case MoneyDonationView = 'money.donation.view';

    /** Stop one's own recurring donation (PAY-18). */
    case MoneyDonationStop = 'money.donation.stop';

    // The legacy subscriptions part.

    /** Read a legacy subscription a payment company runs for a member (PAY-52). */
    case MoneyLegacySubscriptionView = 'money.legacySubscription.view';

    /** Move one's own membership from a legacy subscription to a saved method (PAY-59). */
    case MoneyLegacySubscriptionMove = 'money.legacySubscription.move';

    /** Tie a legacy subscription to its member, or end it (PAY-52, PAY-58). */
    case MoneyLegacySubscriptionManage = 'money.legacySubscription.manage';

    /** Read the payments that arrived for no member on record (PAY-54). */
    case MoneyHeldPaymentView = 'money.heldPayment.view';

    /**
     * Give a payment that arrived for no member to the member it was for (PAY-54). Refunding such a
     * payment instead is asked under `money.payment.refund`, for a person only (PRM-14).
     */
    case MoneyHeldPaymentAssign = 'money.heldPayment.assign';

    // The read-in part.

    /** Read the sales a register or a payment company took outside the system (PAY-61). */
    case MoneyOutsideSaleView = 'money.outsideSale.view';

    /** Read how what the payment companies report agrees with the ledger (PAY-14). */
    case MoneyReconciliationView = 'money.reconciliation.view';

    /** Read a payment company's reports now, and settle a difference (PAY-14). */
    case MoneyReconciliationRun = 'money.reconciliation.run';

    /** Export the ledger as a plain file for the books (PAY-15). */
    case MoneyAccountingExport = 'money.accounting.export';

    // The billing switch part.

    /** Read shadow billing, the matching of saved cards and which memberships are switched (MIG-15, MIG-13). */
    case MoneySwitchView = 'money.switch.view';

    /** Switch a membership's biller, or hand it back (MIG-14, MIG-16). */
    case MoneySwitchManage = 'money.switch.manage';

    // The notifications part.

    /** Read a person's choices of how they are told what (NTF-3). */
    case MessagesPreferenceView = 'messages.preference.view';

    /** Change one's own choices of how one is told what (NTF-3). */
    case MessagesPreferenceChange = 'messages.preference.change';

    /** Give one's consent to be sent texts (MSG-9). */
    case MessagesTextConsentGive = 'messages.textConsent.give';

    /** Withdraw a person's consent to be sent texts, one's own or, at a person's word, theirs (MSG-9). */
    case MessagesTextConsentWithdraw = 'messages.textConsent.withdraw';

    // The mailing lists part.

    /** Subscribe to a mailing list, or unsubscribe from one (MSG-5). */
    case MessagesSubscriptionOwn = 'messages.subscription.own';

    /** Read the mailing lists (MSG-3). */
    case MessagesListView = 'messages.list.view';

    /** Read who is on a mailing list (MSG-3). */
    case MessagesListViewMembers = 'messages.list.viewMembers';

    /** Make, change or retire a mailing list (MSG-3). */
    case MessagesListManage = 'messages.list.manage';

    // The blasts part.

    /** Read the blasts, written and sent (MSG-4). */
    case MessagesBlastView = 'messages.blast.view';

    /** Write a blast, preview it and send it to oneself as a test (MSG-4). */
    case MessagesBlastWrite = 'messages.blast.write';

    /** Send a blast. A holding can limit it to one mailing list (MSG-4, MSG-7, PRM-5). */
    case MessagesBlastSend = 'messages.blast.send';

    // The channels part.

    /** Read the automatic channels and who they hold (SLK-4). */
    case MessagesChannelView = 'messages.channel.view';

    /** Make, change or retire an automatic channel (SLK-4). */
    case MessagesChannelManage = 'messages.channel.manage';

    // The pages part.

    /** Read a page made for an audience one is in (CNT-1, CNT-2). */
    case MessagesPageRead = 'messages.page.read';

    /** Read every page, whatever its audience (CNT-1). */
    case MessagesPageViewAll = 'messages.page.viewAll';

    /** Write a page, give it its audience and its files, and retire it (CNT-1, CNT-4). */
    case MessagesPageManage = 'messages.page.manage';

    // The reports part.

    /** Run a report of the catalogue (REP-4). */
    case ReportsReportRun = 'reports.report.run';

    /** Keep one's own saved views of a report (REP-3). */
    case ReportsSavedViewOwn = 'reports.savedView.own';

    /** Schedule a report to be sent, and stop a schedule (REP-5). */
    case ReportsScheduleManage = 'reports.schedule.manage';

    /**
     * Read the numbers to watch, each one count with its written definition (REP-1, REP-6). A number is
     * given only to a holder of the permission of what it counts, for every record.
     */
    case ReportsMetricView = 'reports.metric.view';

    // The checkout guard part.

    /** Read how the checkout guard stands: attempts counted, whether checkout is paused (SEC-12). */
    case SystemCheckoutView = 'system.checkout.view';

    /** Pause or restart checkout, and set when a challenge is asked (SEC-12, SEC-15). */
    case SystemCheckoutManage = 'system.checkout.manage';

    // Signing in on a frontend.

    /**
     * Pass on what a person typed to sign in, to give a reauthentication or to change how they sign in, to the
     * operations only a first-party frontend may call (API-13, API-17, SEC-54). It is the mark of a
     * frontend's key, which holds it beside stating the caller's address and names the one client it
     * serves. No operation requires it of a caller: the API layer reads it on the key alone, never on the
     * person a call is made for, and a person holds it only so as to give it to a key.
     */
    case SystemSignInPass = 'system.signIn.pass';

    // The access part.

    /**
     * Ask the access check whether the person who showed a code may go in now: the one permission a
     * reader's key needs, and one a key may hold (ACC-8, ACC-14, PRM-14). It is not marked as reading
     * personal data, since an answer names only the holder of the code shown, by a short name, and every
     * check is recorded.
     */
    case AccessCheckStart = 'access.check.start';

    // The printed codes part.

    /** List a person's printed codes, the revoked ones included, but never a code itself (ACC-4). */
    case AccessPrintedCodeView = 'access.printedCode.view';

    /**
     * Make a printed code for a person, and revoke one (ACC-4). For a person only: making a way in is not
     * for a key, as making a key is not (PRM-14).
     */
    case AccessPrintedCodeManage = 'access.printedCode.manage';

    // The hardware part.

    /** See the hardware the organization has attached or placed, with each piece's heartbeat (D38). */
    case AccessHardwareView = 'access.hardware.view';

    /**
     * Add hardware, set it up, change it, revoke it and retire it, and set what it shows and its
     * demonstration (D38, R586). For a person only: making a way for hardware to get a key is not for a
     * key, as making a key is not (PRM-14).
     */
    case AccessHardwareManage = 'access.hardware.manage';

    // The shops, tools and areas part.

    /** See the shops, the named groups of tools and areas a shop steward is responsible for (D109, D126, ACC-29). */
    case AccessShopView = 'access.shop.view';

    /** Add, rename and retire a shop (ACC-29). Never limited to a shop: a shop steward does not make shops. */
    case AccessShopManage = 'access.shop.manage';

    /** See the tools that access is controlled to, with whether each is in service and the hardware located there (ACC-29, ACC-12). */
    case AccessToolView = 'access.tool.view';

    /** Add, change and retire a tool (ACC-29). */
    case AccessToolManage = 'access.tool.manage';

    /** See the areas that access is controlled to, with whether each is in service and the hardware located there (ACC-29, ACC-12). */
    case AccessAreaView = 'access.area.view';

    /** Add, change and retire an area, and mark it as an outside door of the building (ACC-29). */
    case AccessAreaManage = 'access.area.manage';

    /** Take a tool or an area out of service with a reason, and return it to service (ACC-12, R598). */
    case AccessOutOfServiceMark = 'access.outOfService.mark';
    // The events part.

    /** Read the rooms events are held in (EVT-25). */
    case EventsRoomView = 'events.room.view';

    /** Add, rename and retire a room events are held in (EVT-25). */
    case EventsRoomManage = 'events.room.manage';

    /** Add, rename and retire the organization's own categories of event (EVT-29). */
    case EventsCategoryManage = 'events.category.manage';

    /** Read the courses, the reusable definitions of classes, with their defaults and age lines (EVT-1, AGE-4). */
    case EventsCourseView = 'events.course.view';

    /** Add, change and retire a course, with its default prices, length, seats and age lines (EVT-1, AGE-4, PRM-13). */
    case EventsCourseManage = 'events.course.manage';

    /** Read every event as admins see it, drafts and private events included, with an online event's link (ADM-1, EVT-26). */
    case EventsEventViewAll = 'events.event.viewAll';

    /**
     * Schedule, change, publish, move, cancel and repeat an event, and hold a room for a private use
     * (EVT-1, EVT-8, EVT-15, EVT-25, EVT-26).
     */
    case EventsEventManage = 'events.event.manage';

    /**
     * Read a published event made for an audience one is in, as an event for members is for the members
     * (EVT-2, EVT-12). No role gives it: a person in the event's audience holds it for that event.
     */
    case EventsEventRead = 'events.event.read';

    // The registrations part.

    /** Register oneself, or a child one is the guardian of, for an event (EVT-3, AGE-6). No role gives it. */
    case EventsRegistrationRegister = 'events.registration.register';

    /** Read one's own registrations for events, or a child's (POR-8). No role gives it. */
    case EventsRegistrationView = 'events.registration.view';

    /**
     * Cancel a registration for an event (EVT-7): one's own, or a child's, until the event starts; and every
     * registration for a role that manages events, as the events role does.
     */
    case EventsRegistrationCancel = 'events.registration.cancel';

    /** List who is registered for an event, with where each registration stands and whether the waiver is signed (ADM-1). */
    case EventsRegistrationViewAll = 'events.registration.viewAll';

    /** Register a person for an event as an admin, with a reason, at no charge or with an invoice left to pay (EVT-3). */
    case EventsRegistrationManage = 'events.registration.manage';

    /**
     * Prove the address a registration's confirmation was sent to, by the button in that email (EVT-4,
     * SEC-32). No role gives it: only the token of that one link, for the registration it was issued for.
     */
    case EventsRegistrationConfirmAddress = 'events.registration.confirmAddress';

    // The search part.

    /**
     * Search across the system for what one may read (ADM-13). It gives no record by itself: each type is
     * searched only for a caller who may list it, and each line is read through the record's own
     * operation. For a person only, for their own search alone.
     */
    case SystemSearchOwn = 'system.search.own';

    /** Read how search stands: whether it is set up and working, and how much each group's copy holds (R602). */
    case SystemSearchView = 'system.search.view';

    /** Order the search copy rebuilt from the records, for one group or for all (R602). */
    case SystemSearchManage = 'system.search.manage';

    // The activity part.

    /**
     * Read a person's activity, one list in time order (ADM-2, R525). Each type of line asks its own
     * part's permission besides. No relationship gives it, so the list is an admin's.
     */
    case MembersActivityView = 'members.activity.view';

    /**
     * Read the access record: every scan at a door or a machine, with its answer and the key that asked
     * (ACC-13, SEC-8). Reading it asks a recent reauthentication as well.
     */
    case AccessRecordView = 'access.record.view';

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
            self::MembersAgreementManage => Area::Members,
            // The membership changes part.
            self::MembersMembershipChange,
            self::MembersHouseholdManage => Area::Members,
            // The joining part.
            self::MembersJoiningOwn,
            self::MembersJoiningApprove => Area::Members,
            // The claims part.
            self::MembersClaimView,
            self::MembersClaimInvite => Area::Members,
            // The hand-overs part.
            self::MembersHandOverStart,
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => Area::Members,
            // The directory part.
            self::MembersProfileFieldManage,
            self::MembersDirectoryOwn,
            self::MembersDirectorySearch => Area::Members,
            // The services part.
            self::MembersServiceHoldingView,
            self::MembersServiceHoldingList,
            self::MembersServiceHoldingTake,
            self::MembersServiceHoldingAssign,
            self::MembersServiceUnitView,
            self::MembersServiceUnitManage => Area::Members,
            self::MoneyServiceManage => Area::Money,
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
            self::MoneyLegacySubscriptionMove,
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
            self::MessagesPageRead,
            self::MessagesPageViewAll,
            self::MessagesPageManage => Area::Messages,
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
            self::AccessPrintedCodeManage => Area::Access,
            // The hardware part.
            self::AccessHardwareView,
            self::AccessHardwareManage => Area::Access,
            // The shops, tools and areas part.
            self::AccessShopView,
            self::AccessShopManage,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => Area::Access,
            // The events part.
            self::EventsRoomView,
            self::EventsRoomManage,
            self::EventsCategoryManage,
            self::EventsCourseView,
            self::EventsCourseManage,
            self::EventsEventViewAll,
            self::EventsEventManage,
            self::EventsEventRead => Area::Events,
            // The registrations part.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationCancel,
            self::EventsRegistrationViewAll,
            self::EventsRegistrationManage,
            self::EventsRegistrationConfirmAddress => Area::Events,
            // The search part.
            self::SystemSearchOwn,
            self::SystemSearchView,
            self::SystemSearchManage => Area::System,
            // The activity part.
            self::MembersActivityView => Area::Members,
            self::AccessRecordView => Area::Access,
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
            self::SystemJobRetry => Level::Work,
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
            // The membership changes part.
            self::MembersMembershipChange,
            self::MembersHouseholdManage => Level::Work,
            // The joining part.
            self::MembersJoiningOwn => Level::None,
            self::MembersJoiningApprove => Level::Manage,
            // The claims part.
            self::MembersClaimView => Level::View,
            self::MembersClaimInvite => Level::Work,
            // The hand-overs part.
            self::MembersHandOverStart => Level::Work,
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => Level::None,
            // The directory part.
            self::MembersProfileFieldManage => Level::Manage,
            self::MembersDirectoryOwn,
            self::MembersDirectorySearch => Level::None,
            // The services part.
            self::MembersServiceHoldingView,
            self::MembersServiceHoldingList,
            self::MembersServiceUnitView => Level::View,
            self::MembersServiceHoldingTake => Level::None,
            self::MembersServiceHoldingAssign,
            self::MembersServiceUnitManage => Level::Work,
            self::MoneyServiceManage => Level::Manage,
            // The ledger part.
            self::MoneyInvoiceList,
            self::MoneyInvoiceView,
            self::MoneyPaymentList,
            self::MoneyPaymentView => Level::View,
            self::MoneyInvoiceRaise,
            self::MoneyInvoicePay,
            self::MoneyPaymentRecordOutside => Level::Work,
            self::MoneyInvoiceAdjust,
            self::MoneyCreditPayOut => Level::Manage,
            // The payments part.
            self::MoneyPaymentMethodView => Level::View,
            self::MoneyPaymentMethodChange => Level::None,
            self::MoneyChargeSettleByHand => Level::Work,
            // The billing part.
            self::MoneyAccountView,
            self::MoneyBillingView => Level::View,
            self::MoneyBillingRun => Level::Manage,
            // The recovery part.
            self::MoneyRecoveryList,
            self::MoneyRecoveryView => Level::View,
            self::MoneyRecoveryWork => Level::Work,
            self::MoneyRecoveryManage => Level::Manage,
            // The payment reports part.
            self::MoneyPaymentRefund => Level::Manage,
            self::MoneyDisputeView => Level::View,
            self::MoneyDisputeWork => Level::Work,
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
            self::MoneyLegacySubscriptionMove => Level::None,
            self::MoneyLegacySubscriptionManage => Level::Manage,
            self::MoneyHeldPaymentAssign => Level::Work,
            // The read-in part.
            self::MoneyOutsideSaleView,
            self::MoneyReconciliationView => Level::View,
            self::MoneyReconciliationRun => Level::Work,
            self::MoneyAccountingExport => Level::Manage,
            // The billing switch part.
            self::MoneySwitchView => Level::View,
            self::MoneySwitchManage => Level::Manage,
            // The notifications part.
            self::MessagesPreferenceView => Level::View,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentGive => Level::None,
            self::MessagesTextConsentWithdraw => Level::Work,
            // The mailing lists part.
            self::MessagesSubscriptionOwn => Level::None,
            self::MessagesListView => Level::View,
            self::MessagesListViewMembers => Level::Work,
            self::MessagesListManage => Level::Manage,
            // The blasts part.
            self::MessagesBlastView => Level::View,
            self::MessagesBlastWrite,
            self::MessagesBlastSend => Level::Work,
            // The channels part.
            self::MessagesChannelView => Level::View,
            self::MessagesChannelManage => Level::Manage,
            // The pages part.
            self::MessagesPageRead => Level::None,
            self::MessagesPageViewAll => Level::View,
            self::MessagesPageManage => Level::Manage,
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
            // The hardware part.
            self::AccessHardwareView => Level::View,
            self::AccessHardwareManage => Level::Manage,
            // The shops, tools and areas part.
            self::AccessShopView,
            self::AccessToolView,
            self::AccessAreaView => Level::View,
            self::AccessOutOfServiceMark => Level::Work,
            self::AccessShopManage,
            self::AccessToolManage,
            self::AccessAreaManage => Level::Manage,
            // The events part.
            self::EventsRoomView,
            self::EventsCourseView,
            self::EventsEventViewAll => Level::View,
            self::EventsRoomManage,
            self::EventsCategoryManage,
            self::EventsCourseManage,
            self::EventsEventManage => Level::Manage,
            self::EventsEventRead => Level::None,
            // The registrations part: a person registers, reads and cancels their own through a
            // relationship alone; a role that manages events cancels every registration.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationConfirmAddress => Level::None,
            self::EventsRegistrationViewAll => Level::View,
            self::EventsRegistrationCancel,
            self::EventsRegistrationManage => Level::Manage,
            // The search part.
            self::SystemSearchOwn => Level::None,
            self::SystemSearchView => Level::View,
            self::SystemSearchManage => Level::Manage,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => Level::View,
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
            // The joining part.
            self::MembersJoiningOwn => [Relationship::Own, Relationship::ScopeSubject],
            // The hand-overs part.
            self::MembersHandOverUse,
            self::MembersLinkTokenEnd => [Relationship::ScopeSubject],
            // The directory part.
            self::MembersDirectoryOwn => [Relationship::Own],
            // The services part.
            self::MembersServiceHoldingView => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::MembersServiceHoldingTake => [Relationship::Own, Relationship::Payer],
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
            self::MoneyLegacySubscriptionView,
            self::MoneyLegacySubscriptionMove => [Relationship::Own, Relationship::Payer],
            // The notifications part.
            self::MessagesPreferenceView,
            self::MessagesPreferenceChange,
            self::MessagesTextConsentWithdraw => [Relationship::Own],
            self::MessagesTextConsentGive => [Relationship::Own, Relationship::ScopeSubject],
            // The mailing lists part.
            self::MessagesSubscriptionOwn => [Relationship::Own, Relationship::ScopeSubject],
            // The pages part.
            self::MessagesPageRead => [Relationship::Audience],
            // The reports part.
            self::ReportsSavedViewOwn => [Relationship::Own],
            // The access part: no relationship gives the check.
            self::AccessCheckStart => [],
            // The printed codes part: a person neither lists nor makes their own.
            self::AccessPrintedCodeView,
            self::AccessPrintedCodeManage => [],
            // The hardware part: hardware is the organization's, and nobody's own.
            self::AccessHardwareView,
            self::AccessHardwareManage => [],
            // The shops, tools and areas part: each is the organization's, and nobody's own.
            self::AccessShopView,
            self::AccessShopManage,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => [],
            // The events part.
            self::EventsEventRead => [Relationship::Audience],
            // The registrations part.
            // A registration's links reach the one registration each was issued for (SEC-32).
            self::EventsRegistrationRegister => [Relationship::Own, Relationship::Guardian],
            self::EventsRegistrationView,
            self::EventsRegistrationCancel => [Relationship::Own, Relationship::Guardian, Relationship::ScopeSubject],
            self::EventsRegistrationConfirmAddress => [Relationship::ScopeSubject],
            // The search part.
            self::SystemSearchOwn => [Relationship::Own],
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
            // The claims part.
            self::MembersClaimView => true,
            // The directory part.
            self::MembersDirectorySearch => true,
            // The services part.
            self::MembersServiceHoldingView,
            self::MembersServiceHoldingList,
            self::MembersServiceUnitView => true,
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
            // The hardware part: a piece's answer names who added it, and nothing else of a person.
            self::AccessHardwareView,
            self::AccessHardwareManage => false,
            // The shops, tools and areas part: an answer names nobody.
            self::AccessShopView,
            self::AccessShopManage,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => true,
            // The registrations part: a registration names its person.
            self::EventsRegistrationView,
            self::EventsRegistrationViewAll => true,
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
            // The shops, tools and areas part.
            self::AccessShopView,
            self::AccessShopManage,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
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
            // The hardware part: a shop steward keeps the hardware of their shop (D109, D126).
            self::AccessHardwareView,
            self::AccessHardwareManage => [HoldingLimitType::Shop],
            // The shops, tools and areas part: a shop steward keeps their own shop, and makes none.
            self::AccessShopManage => [],
            self::AccessShopView,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => [HoldingLimitType::Shop],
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
            self::MembersAgreementManage => false,
            // The membership changes part.
            self::MembersMembershipChange,
            self::MembersHouseholdManage => false,
            // The joining part.
            self::MembersJoiningOwn,
            self::MembersJoiningApprove => false,
            // The claims part.
            self::MembersClaimView,
            self::MembersClaimInvite => false,
            // The hand-overs part.
            self::MembersHandOverStart,
            self::MembersHandOverUse => false,
            // The single-purpose links part: a link's token alone ends its own session, never a key.
            self::MembersLinkTokenEnd => true,
            // The directory part.
            self::MembersDirectorySearch => true,
            self::MembersProfileFieldManage,
            self::MembersDirectoryOwn => false,
            // The services part.
            self::MembersServiceHoldingView,
            self::MembersServiceHoldingList,
            self::MembersServiceHoldingTake,
            self::MembersServiceHoldingAssign,
            self::MembersServiceUnitView,
            self::MembersServiceUnitManage,
            self::MoneyServiceManage => false,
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
            self::MoneyLegacySubscriptionMove,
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
            self::MessagesPageRead,
            self::MessagesPageViewAll,
            self::MessagesPageManage => false,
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
            // The hardware part: making a way for hardware to get a key is not for a key.
            self::AccessHardwareManage => true,
            self::AccessHardwareView => false,
            // The shops, tools and areas part: none makes a way in or reads people.
            self::AccessShopView,
            self::AccessShopManage,
            self::AccessToolView,
            self::AccessToolManage,
            self::AccessAreaView,
            self::AccessAreaManage,
            self::AccessOutOfServiceMark => false,
            // The events part.
            self::EventsRoomView,
            self::EventsRoomManage,
            self::EventsCategoryManage,
            self::EventsCourseView,
            self::EventsCourseManage,
            self::EventsEventViewAll,
            self::EventsEventManage,
            self::EventsEventRead => false,
            // The registrations part.
            self::EventsRegistrationRegister,
            self::EventsRegistrationView,
            self::EventsRegistrationCancel,
            self::EventsRegistrationViewAll,
            self::EventsRegistrationManage,
            self::EventsRegistrationConfirmAddress => false,
            // The search part: a search is one person's own, so no key searches; a key may read and order the copy.
            self::SystemSearchOwn => true,
            self::SystemSearchView,
            self::SystemSearchManage => false,
            // The activity part.
            self::MembersActivityView,
            self::AccessRecordView => false,
        };
    }
}
