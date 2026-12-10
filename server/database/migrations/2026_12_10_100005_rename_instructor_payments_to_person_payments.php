<?php

/*
 * The payment that hands money to a person is a person payment and the line it pays a person earning, by
 * name alone (docs/design.md INS-4, INS-6, PAY-75): since anyone may be paid back, the payment pays a
 * member's or a volunteer's reimbursement as well as an instructor's pay. Every table, column, index,
 * constraint and sequence of the two says so: `instructor_earnings` to `person_earnings`,
 * `instructor_earning_approvals` to `person_earning_approvals`, `instructor_payments` to `person_payments`,
 * `instructor_payment_lines` to `person_payment_lines` and `instructor_payment_voids` to
 * `person_payment_voids`; the columns `instructor_earning_id` to `person_earning_id` and
 * `instructor_payment_id` to `person_payment_id`.
 *
 * The names rows hold that the catalogues no longer know are rewritten, one UPDATE each, since nothing would
 * read them otherwise: the eight permission keys a role, a certification or an integration key holds, so the
 * treasurer's role keeps what it was given; the types of record a posting to the books keeps; and the type
 * of record a task's assignment, note or resolution keeps. No hook carries either name, so no subscription
 * changes. No other row changes.
 *
 * It refuses while a job waiting in the job queue names one of the renamed classes, since no code after it
 * can work that job; any other job, delayed or retrying, waits on as it is (OPS-11). It empties Laravel's
 * cache and the cache of holdings, which may hold the old names. Kept answers of idempotent calls and audit
 * entries keep the names they were written with, and the rename writes one entry of its own, as the
 * system's doing, that names each old table, record type, permission key and operation with its new one,
 * so a record's entries under both names are tied together (AUD-1, R368). It names the old names as plain
 * strings. Run again, it finds nothing left to rename and writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\Permissions\HoldingsCache;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:instructorPaymentsToPersonPayments';

    /** The tables, old name to new. */
    private const array TABLES = [
        'instructor_earnings' => 'person_earnings',
        'instructor_earning_approvals' => 'person_earning_approvals',
        'instructor_payments' => 'person_payments',
        'instructor_payment_lines' => 'person_payment_lines',
        'instructor_payment_voids' => 'person_payment_voids',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'person_earning_approvals' => ['instructor_earning_id' => 'person_earning_id'],
        'person_payment_lines' => ['instructor_payment_id' => 'person_payment_id', 'instructor_earning_id' => 'person_earning_id'],
        'person_payment_voids' => ['instructor_payment_id' => 'person_payment_id'],
    ];

    /** The stems in the names of an index, a constraint or a sequence. */
    private const array STEMS = [
        'instructor_earning' => 'person_earning',
        'instructor_payment' => 'person_payment',
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'money.instructorEarning.approve' => 'money.personEarning.approve',
        'money.instructorEarning.correct' => 'money.personEarning.correct',
        'money.instructorEarning.mine.view' => 'money.personEarning.mine.view',
        'money.instructorEarning.view' => 'money.personEarning.view',
        'money.instructorPayment.create' => 'money.personPayment.create',
        'money.instructorPayment.mine.view' => 'money.personPayment.mine.view',
        'money.instructorPayment.view' => 'money.personPayment.view',
        'money.instructorPayment.void' => 'money.personPayment.void',
    ];

    /** The records' types, as the audit trail names them, old to new. */
    private const array RECORD_TYPES = [
        'instructorEarning' => 'personEarning',
        'instructorEarningApproval' => 'personEarningApproval',
        'instructorPayment' => 'personPayment',
        'instructorPaymentLine' => 'personPaymentLine',
        'instructorPaymentVoid' => 'personPaymentVoid',
    ];

    /** The operations, old to new. */
    private const array OPERATIONS = [
        'listInstructorEarnings' => 'listAllPersonEarnings',
        'listPersonInstructorEarnings' => 'listPersonPersonEarnings',
        'approveInstructorEarning' => 'approvePersonEarning',
        'correctInstructorEarning' => 'correctPersonEarning',
        'listInstructorPaymentsDue' => 'listPersonPaymentsDue',
        'listInstructorPayments' => 'listAllPersonPayments',
        'recordInstructorPayment' => 'recordPersonPayment',
        'readInstructorPayment' => 'readPersonPayment',
        'voidInstructorPayment' => 'voidPersonPayment',
        'listPersonInstructorPayments' => 'listPersonPersonPayments',
    ];

    /** The types of record a posting to the books keeps, old to new. */
    private const array POSTED_TYPES = [
        'instructorPayment' => 'personPayment',
        'instructorPaymentVoid' => 'personPaymentVoid',
    ];

    /** The tables that keep a task's type of record. */
    private const array TASK_TABLES = ['task_assignments', 'task_notes', 'task_resolutions'];

    /**
     * Refuse while a waiting job names a renamed class, rename the tables and what they hold, rewrite the
     * names held in rows, and write the rename's entry.
     *
     * @throws RuntimeException While a job waiting in the job queue names a renamed class.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar("SELECT count(*) FROM jobs WHERE payload LIKE '%InstructorEarning%' OR payload LIKE '%InstructorPayment%'");
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) that name a class by its old name, which no code after this migration can work. Let the workers work them on the code before it, then upgrade again.");
        }
        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE IF EXISTS {$old} RENAME TO {$new}");
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                if ((bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?)', [$table, $old])) {
                    DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
                }
            }
        }
        $this->renameIndexesAndConstraints(array_values(self::TABLES));

        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE role_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            DB::update('UPDATE certification_permissions SET permission = ? WHERE permission = ?', [$new, $old]);
            // An integration key holds its permissions as a list of keys.
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        foreach (self::POSTED_TYPES as $old => $new) {
            DB::update('UPDATE accounting_postings SET record_type = ? WHERE record_type = ?', [$new, $old]);
        }
        foreach (self::TASK_TABLES as $table) {
            DB::update("UPDATE {$table} SET record_type = ? WHERE record_type = ?", ['personEarning', 'instructorEarning']);
        }
        DB::statement('DELETE FROM cache');

        $renamed = [];
        foreach (['table' => self::TABLES, 'recordType' => self::RECORD_TYPES, 'permission' => self::PERMISSIONS, 'operation' => self::OPERATIONS] as $what => $names) {
            foreach ($names as $old => $new) {
                $renamed["{$what}.{$old}"] = [$old, $new];
            }
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(pathinfo(__FILE__, PATHINFO_FILENAME), $renamed));
        app(HoldingsCache::class)->forget();
    }

    /**
     * Rename each constraint, then each index and sequence left, of the tables named, whose name holds an
     * old stem. A constraint's index takes its constraint's new name.
     *
     * @param  list<string>  $tables  The tables, by their new names.
     */
    private function renameIndexesAndConstraints(array $tables): void
    {
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => str_replace(array_keys(self::STEMS), array_values(self::STEMS), $name);
        $old = "(%s LIKE '%%instructor_earning%%' OR %s LIKE '%%instructor_payment%%')";

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list}) AND ".sprintf($old, 'conname', 'conname')) as $row) {
            DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$rename($row->conname)}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list}) AND ".sprintf($old, 'indexname', 'indexname')) as $row) {
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$rename($row->indexname)}");
        }
        foreach (DB::select('SELECT sequencename FROM pg_sequences WHERE schemaname = current_schema() AND '.sprintf($old, 'sequencename', 'sequencename')) as $row) {
            DB::statement("ALTER SEQUENCE {$row->sequencename} RENAME TO {$rename($row->sequencename)}");
        }
    }
};
