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

    /**
     * See a person's contact details, emergency contact and guardians (SEC-10, R76). No operation
     * requires it. The visibility class profile names it.
     */
    case MembersPersonViewProfile = 'members.person.viewProfile';

    /**
     * See how a person signs in: their sign-in address and whether a second factor is set up (SEC-10,
     * R76). No operation requires it. The visibility class signIn names it.
     */
    case MembersPersonViewSignIn = 'members.person.viewSignIn';

    /**
     * See what admins record about a person for their own work, the reason for a suspension among it
     * (SEC-10, R76). No operation requires it. The visibility class admin names it.
     */
    case MembersPersonViewAdmin = 'members.person.viewAdmin';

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
     * ask for a fresh proof (SEC-21, API-18, SEC-59).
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

    /** Read the installed providers and their recent faults (ADM-4). */
    case SystemProviderView = 'system.provider.view';

    /** Change a provider's state and run its test (INT-15, SEC-25). */
    case SystemProviderManage = 'system.provider.manage';

    /** Change a provider's keys and settings (INT-6, PRM-2). */
    case SystemProviderChangeKeys = 'system.provider.changeKeys';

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

    /** Process a stored incoming webhook again (OPS-13). */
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

    /**
     * The area the permission belongs to.
     */
    public function area(): Area
    {
        return match ($this) {
            self::MembersPersonList,
            self::MembersPersonView,
            self::MembersPersonViewAge,
            self::MembersPersonViewProfile,
            self::MembersPersonViewSignIn,
            self::MembersPersonViewAdmin,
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
            self::SystemProviderView,
            self::SystemProviderManage,
            self::SystemProviderChangeKeys,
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
            self::SystemProviderView,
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
            self::MembersPersonViewProfile,
            self::MembersPersonViewSignIn,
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
            self::MembersPersonViewAdmin,
            self::MembersMembershipAssign,
            self::MoneyPlanManage,
            self::MessagesNotificationManage,
            self::SystemClientManage,
            self::SystemIntegrationKeyManage,
            self::SystemProviderManage,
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
            self::SystemProviderChangeKeys,
            self::SystemCallerAddressState => null,
            self::MembersSignInOwn,
            self::SystemQueueWork => Level::None,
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
            self::MembersPersonViewProfile,
            self::MembersPersonViewSignIn,
            self::MembersPersonViewAdmin,
            self::MembersMembershipList,
            self::MembersMembershipView,
            self::MessagesRecordView,
            self::SystemWebhookDeliveryView,
            self::SystemWebhookDeliveryReplay,
            self::SystemIncomingWebhookView,
            self::SystemAuditView,
            self::SystemLogView => true,
            default => false,
        };
    }
}
