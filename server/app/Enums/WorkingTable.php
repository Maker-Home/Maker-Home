<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Audit\WorkingStore;

/**
 * The working tables: the one list, in one file, of the tables that hold working state and not records
 * (docs/design.md AUD-1, D154).
 *
 * Working state is what the system keeps in order to run: counters, claims, run rows, stamps, the stored
 * log. Its rows are written without audit entries. Every table not on this list is a record table, and
 * the write guard refuses any insert, update or delete on it that the audited model did not open. Adding
 * a case is a review point: a standards review checks that what the table holds is working state.
 *
 * A table Laravel or Passport writes with its own queries is written by the framework, and the guard
 * lets every write to it through. Every other one is written through {@see WorkingStore}
 * and in no other way.
 */
enum WorkingTable: string
{
    case Migrations = 'migrations';
    case Jobs = 'jobs';
    case FailedJobs = 'failed_jobs';
    case Cache = 'cache';
    case CacheLocks = 'cache_locks';
    case LaravelSessions = 'laravel_sessions';
    case OauthAccessTokens = 'oauth_access_tokens';
    case OauthRefreshTokens = 'oauth_refresh_tokens';
    case OauthAuthCodes = 'oauth_auth_codes';
    case MigrationSteps = 'migration_steps';
    case SchedulerRuns = 'scheduler_runs';
    case IdempotencyKeys = 'idempotency_keys';
    case KeyActivity = 'key_activity';
    case KeyAddresses = 'key_addresses';
    case SecurityEvents = 'security_events';
    case HookOutbox = 'hook_outbox';
    case HookDeliveries = 'hook_deliveries';
    case IncomingWebhooks = 'incoming_webhooks';
    case IncomingWebhookDigestKeys = 'incoming_webhook_digest_keys';
    case PluginFaults = 'plugin_faults';
    case LogEntries = 'log_entries';
    case BackupRuns = 'backup_runs';
    case SignInSessionUses = 'sign_in_session_uses';
    case ReauthenticationUses = 'reauthentication_uses';
    case MembershipAnnouncements = 'membership_announcements';
    case RoleGrantUses = 'role_grant_uses';
    case CertificationHoldingUses = 'certification_holding_uses';
    case RoleEndAnnouncements = 'role_end_announcements';
    case RoleNeedAnnouncements = 'role_need_announcements';
    case ImportRuns = 'import_runs';
    case ImportUnplacedRecords = 'import_unplaced_records';
    case ImportComparisonRows = 'import_comparison_rows';

    // The notifications part.
    case NotificationStepSends = 'notification_step_sends';
    case PhoneConfirmationCodes = 'phone_confirmation_codes';

    // The checkout guard part.
    case CheckoutAttemptCounts = 'checkout_attempt_counts';
    case CheckoutGuardClaims = 'checkout_guard_claims';

    // The reports part.
    case ReportRuns = 'report_runs';
    case ReportScheduleSends = 'report_schedule_sends';

    // The billing part.
    case BillingRunRows = 'billing_run_rows';
    case ComingChargeAnnouncements = 'coming_charge_announcements';

    // The recovery part.
    case RecoveryAnnouncements = 'recovery_announcements';

    // The services part.
    case ItemAnnouncements = 'item_announcements';

    // The purchases part.
    case PurchaseDetails = 'purchase_details';

    // The legacy subscriptions part.
    case LegacyShadowRows = 'legacy_shadow_rows';

    // The read-in part.
    case ReadInMarks = 'read_in_marks';

    // The broadcasts part.
    case BroadcastRecipients = 'broadcast_recipients';

    // The channels part.
    case DirectorySyncMarks = 'directory_sync_marks';
    case DirectorySyncAdditions = 'directory_sync_additions';
    case DirectorySyncRefusals = 'directory_sync_refusals';

    // The shadow billing part.
    case ShadowCharges = 'shadow_charges';

    // The payment reports part.
    case UnmatchedPaymentReports = 'unmatched_payment_reports';

    // The task lists part.
    case TasksCounted = 'tasks_counted';

    // The settings part: what replacing the master key needs.
    case ProcessMasterKeys = 'process_master_keys';

    // The badges part.
    case BadgeEnrollmentUses = 'badge_enrollment_uses';

    // The people part.
    case AgeBandAnnouncements = 'age_band_announcements';
    case AffiliationExpiryAnnouncements = 'affiliation_expiry_announcements';

    // The access cards part.
    case AccessCardDigestKeys = 'access_card_digest_keys';

    // The certifications part.
    case CertificationAnnouncements = 'certification_announcements';

    // The registrations part.
    case AttendanceDueAnnouncements = 'attendance_due_announcements';
    case RegistrationMessageReadMarks = 'registration_message_read_marks';

    // The teaching offers part.
    case TeacherNeededAnnouncements = 'teacher_needed_announcements';

    // The no-shows part.
    case NoShowAnnouncements = 'no_show_announcements';

    // The agreements part.
    case AgreementAnnouncements = 'agreement_announcements';

    // The billing switch part.
    case SourceRollWrites = 'source_roll_writes';

    // The imports part.
    case ImportedMemberNotices = 'imported_member_notices';

    // The access part.
    case ToolSessionEndAnnouncements = 'tool_session_end_announcements';

    // The hardware part.
    case HardwareReleaseKeys = 'hardware_release_keys';
    case HardwareHealth = 'hardware_health';

    // The plugins part.
    case PluginConnectionStates = 'plugin_connection_states';

    // The accounting export part.
    case AccountingPostings = 'accounting_postings';
    case AccountingPayees = 'accounting_payees';

    /**
     * Why the table holds working state and not a record: one line, for the review.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Migrations => "Laravel's record of which migrations have run.",
            self::Jobs => "Laravel's job queue and its workers' claims on each job.",
            self::FailedJobs => "Laravel's jobs that failed for good, kept to retry or read.",
            self::Cache => "Laravel's cache, where the rate limit counters are kept (SEC-7).",
            self::CacheLocks => "The locks of Laravel's cache.",
            self::LaravelSessions => "Laravel's store of the sign-in pages' browser sessions.",
            self::OauthAccessTokens => "Passport's issued tokens, which it revokes by query; the sign-in session is the record.",
            self::OauthRefreshTokens => "Passport's renewal values, rotated at each renewal (API-15).",
            self::OauthAuthCodes => "Passport's one-time sign-in codes (API-14).",
            self::MigrationSteps => 'The deferred steps of each migration and how each went (OPS-11).',
            self::SchedulerRuns => "The scheduler's row for every run (OPS-12).",
            self::IdempotencyKeys => 'Each idempotency key and the first answer it was given (API-4).',
            self::KeyActivity => 'The stamp of when each integration key last called (INT-14).',
            self::KeyAddresses => 'The addresses each integration key called from, and its calls from each a day, for the alert on unusual use (SEC-28).',
            self::SecurityEvents => 'Security events as they are counted (SEC-28).',
            self::HookOutbox => 'Hooks announced in a transaction, waiting to be fanned out (INT-7).',
            self::HookDeliveries => 'Each delivery of a hook to a subscription and how it went (INT-8).',
            self::IncomingWebhooks => 'Incoming webhook calls as they arrived, worked in order (OPS-13).',
            self::IncomingWebhookDigestKeys => 'The secret the record an incoming webhook call is about is digested under, kept encrypted so it outlives a master key (R352, SEC-64).',
            self::PluginFaults => 'Each fault caught at a plugin\'s boundary, kept when its call rolls back (INT-11).',
            self::LogEntries => 'The stored log an admin searches (LOG-4).',
            self::BackupRuns => 'The record of each backup run and restore test (OPS-36).',
            self::SignInSessionUses => 'When each sign-in session was last used, stamped on every call (SEC-21).',
            self::ReauthenticationUses => 'The claim that a reauthentication given for one call has been used by it (SEC-59).',
            self::MembershipAnnouncements => 'Which change of standing was announced for which membership on which day, so each is announced once (MEM-6).',
            self::RoleGrantUses => 'When each given role last allowed something, stamped at most once an hour (PRM-8).',
            self::CertificationHoldingUses => 'When each holding of a certification last gave a permission that was used, stamped at most once an hour (PRM-8).',
            self::RoleEndAnnouncements => 'Which ended holdings of a role were announced, so each end is announced once (section 6.3).',
            self::RoleNeedAnnouncements => 'Which holding of a role that carries the global admin permission was announced on which day as kept working past a needed certification that stopped counting, so each is announced once a day (PRM-7).',
            self::ImportRuns => 'Each run of an import, where it stands and what it did; what it writes to records is audited apart (MIG-3, R88).',
            self::ImportUnplacedRecords => 'The records an import run could not place and why, purged with their run (MIG-3, R88).',
            self::ImportComparisonRows => 'The lines of an import run\'s comparison with its source, purged with their run (MIG-3, R88).',
            // The notifications part.
            self::NotificationStepSends => 'The claim that a step of a sequence was sent for its reason, so each step is sent once (NTF-4).',
            self::PhoneConfirmationCodes => 'The code standing for a person\'s phone number, as keyed fingerprints of the number and the code, with when it ends, its wrong answers and its use; the confirmation itself is on the person\'s record (SEC-14).',
            // The checkout guard part.
            self::CheckoutAttemptCounts => 'The counts of checkout attempts and how each ended, by source and window, which the guard reads (SEC-12).',
            self::CheckoutGuardClaims => 'The claim that a checkout\'s outcome was counted, or a change of checkout alerted, so each is done once (SEC-12).',
            // The reports part.
            self::ReportRuns => 'A report\'s kept result, run on a schedule or asked for, purged once it no longer stands (REP-5).',
            self::ReportScheduleSends => 'The claim that a report schedule was sent for a day it was due, so each day is sent once and one missed or left part way is finished (REP-5).',
            // The billing part.
            self::BillingRunRows => 'The rows of a billing run: each payer asked about on a day and what it led to (PAY-33).',
            self::ComingChargeAnnouncements => 'Which coming renewal or soon expiring card was announced, so each is announced once (PAY-20).',
            // The recovery part.
            self::RecoveryAnnouncements => 'Which moment of a case of a failed payment was announced, so each is announced once (PAY-23).',
            // The services part.
            self::ItemAnnouncements => 'Which moment of a holding of an extra service was announced, so each is announced once (SVC-6).',
            // The purchases part.
            self::PurchaseDetails => 'What was typed for a purchase not yet completed, under the keyring: deleted when it is completed or canceled and purged by age otherwise, since only completing it makes records (PAY-2, MEM-4).',
            // The legacy subscriptions part.
            self::LegacyShadowRows => 'What a legacy subscription\'s notification would have recorded while the source bills, for the comparison (MIG-37).',
            // The read-in part.
            self::ReadInMarks => 'How far each read of a payment company\'s reports has come, so the next read goes on from there (SEC-45).',
            // The broadcasts part.
            self::BroadcastRecipients => 'A broadcast\'s recipients as worked out for a send, so each is worked out once; what was handed over is on each message\'s record (MSG-4, MSG-8).',
            // The channels part.
            self::DirectorySyncMarks => 'When each directory sync was last checked against its set of people (SLK-4).',
            self::DirectorySyncAdditions => 'Which qualifying people a directory sync\'s run found in it or added, so a person who leaves by choice is not put back; deleted when they stop qualifying (SLK-4).',
            self::DirectorySyncRefusals => 'Which additions and removals the chat service did not allow in a directory sync, so the role is told once and a refused removal waits behind the others (SLK-4).',
            // The shadow billing part.
            self::ShadowCharges => 'What would have been charged on a day for what the import source bills, while nothing is charged (MIG-15).',
            // The payment reports part.
            self::UnmatchedPaymentReports => 'A payment company\'s report that matched no charge yet, in the system\'s terms and never the call\'s body (INT-16).',
            // The task lists part.
            self::TasksCounted => 'Which tasks of a task list a place was told of by a line that counted them, or that were waiting when it began to be posted each task, so none is posted twice or never (QUE-4).',
            // The settings part.
            self::ProcessMasterKeys => 'Which master key each running worker and scheduler encrypts under, heard from as it runs, so a retired key is not said free to leave while one still writes under it (SEC-64).',
            // The badges part.
            self::BadgeEnrollmentUses => 'When each enrolled phone\'s badge was last accepted, and the moment its code said it was made, stamped at every accepted scan so a code is used once (ACC-5).',
            // The people part.
            self::AgeBandAnnouncements => 'Which birthday that moves a person into another age band was told ahead, so each is told once (AGE-7).',
            self::AffiliationExpiryAnnouncements => 'Which affiliation for a lower price was told as running out, so each is told once (MEM-23).',
            // The access cards part.
            self::AccessCardDigestKeys => 'The secret access cards\' numbers are digested under, kept encrypted so it outlives a master key (ACC-6, SEC-64).',
            // The certifications part.
            self::CertificationAnnouncements => 'Which moment of which period of a certification was announced to its holder, so each is announced once (CERT-8).',
            // The registrations part.
            self::AttendanceDueAnnouncements => 'Which events were announced as having their attendance due, so each is announced once (EVT-24).',
            self::RegistrationMessageReadMarks => 'How far each person has read each registration\'s thread, so the messages unread to them are worked out (EVT-46).',
            self::TeacherNeededAnnouncements => 'Which programs and classes were announced as needing a teacher, so each is announced once while it lasts (EVT-18).',
            // The no-shows part.
            self::NoShowAnnouncements => 'Which registrations were announced as no-shows that count, so each is announced once however often its person is settled (EVT-21).',
            // The agreements part.
            self::AgreementAnnouncements => 'Which person was told to sign a new version of an agreement again by a day, and at which moment, so each is told once (AGR-3).',
            // The billing switch part.
            self::SourceRollWrites => 'What the hourly write of the import source\'s roll did for each person, written once for each state, so the task list shows it (MIG-42).',
            // The imports part.
            self::ImportedMemberNotices => 'Which notice asking a member brought by the import for the agreements or their ID check was sent, and its number, so each is sent once and the reminders are spaced (MIG-24).',
            // The access part.
            self::ToolSessionEndAnnouncements => 'Which tool sessions had their end announced, by whatever ended them or by their limit passing, so each end is announced once (ACC-9).',
            // The hardware part.
            self::HardwareReleaseKeys => 'The seed of each type of hardware\'s key its releases are signed with, kept encrypted so it outlives a master key (HW-15, SEC-64).',
            self::HardwareHealth => 'The faults each piece of hardware last reported, replaced whole by its next report (HW-15, R520).',
            // The plugins part.
            self::PluginConnectionStates => 'The hash of each state of one use a plugin\'s connection by OAuth was started with, kept ten minutes (INT-17).',
            // The accounting export part.
            self::AccountingPostings => 'Where each record of money stands at the books, with its tries, its last fault and what the books made of it, as the payment companies\' own transactions are kept: the ledger is the record (PAY-15, QBO-10).',
            self::AccountingPayees => 'The books\' own id for a person as a customer or a vendor, kept so no posting makes a second (QBO-3, QBO-4).',
        };
    }

    /**
     * Who writes it.
     */
    public function writer(): WorkingTableWriter
    {
        return match ($this) {
            self::Migrations, self::Jobs, self::FailedJobs, self::Cache, self::CacheLocks, self::LaravelSessions,
            self::OauthAccessTokens, self::OauthRefreshTokens, self::OauthAuthCodes => WorkingTableWriter::Framework,
            default => WorkingTableWriter::Store,
        };
    }
}
