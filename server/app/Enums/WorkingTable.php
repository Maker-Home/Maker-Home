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
    case Sessions = 'sessions';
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
    case ProviderFaults = 'provider_faults';
    case LogEntries = 'log_entries';
    case BackupRuns = 'backup_runs';
    case SignInSessionUses = 'sign_in_session_uses';
    case FreshProofUses = 'fresh_proof_uses';
    case MembershipAnnouncements = 'membership_announcements';
    case RoleGrantUses = 'role_grant_uses';
    case RoleEndAnnouncements = 'role_end_announcements';
    case ImportRuns = 'import_runs';
    case ImportUnplacedRecords = 'import_unplaced_records';
    case ImportComparisonRows = 'import_comparison_rows';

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
            self::Sessions => "Laravel's store of the sign-in pages' browser sessions.",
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
            self::ProviderFaults => 'Each fault caught at a provider\'s boundary, kept when its call rolls back (INT-11).',
            self::LogEntries => 'The stored log an admin searches (LOG-4).',
            self::BackupRuns => 'The record of each backup run and restore test (OPS-36).',
            self::SignInSessionUses => 'When each sign-in session was last used, stamped on every call (SEC-21).',
            self::FreshProofUses => 'The claim that a fresh proof given for one call has been used by it (SEC-59).',
            self::MembershipAnnouncements => 'Which change of standing was announced for which membership on which day, so each is announced once (MEM-6).',
            self::RoleGrantUses => 'When each given role last allowed something, stamped at most once an hour (PRM-8).',
            self::RoleEndAnnouncements => 'Which ended holdings of a role were announced, so each end is announced once (section 6.3).',
            self::ImportRuns => 'Each run of an import, where it stands and what it did; what it writes to records is audited apart (MIG-3, R88).',
            self::ImportUnplacedRecords => 'The records an import run could not place and why, purged with their run (MIG-3, R88).',
            self::ImportComparisonRows => 'The lines of an import run\'s comparison with its source, purged with their run (MIG-3, R88).',
        };
    }

    /**
     * Who writes it.
     */
    public function writer(): WorkingTableWriter
    {
        return match ($this) {
            self::Migrations, self::Jobs, self::FailedJobs, self::Cache, self::CacheLocks, self::Sessions,
            self::OauthAccessTokens, self::OauthRefreshTokens, self::OauthAuthCodes => WorkingTableWriter::Framework,
            default => WorkingTableWriter::Store,
        };
    }
}
