<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\OperatorFacts;
use App\Enums\Backups\BackupOutcome;
use App\Providers\BackupsServiceProvider;
use App\Services\Audit\MigrationWindow;
use App\Services\Backups\BackupMaker;
use App\Support\Backups\BackupRunRecord;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\FixedOperatorFacts;

/**
 * The `mh backup` commands (docs/design.md OPS-14, OPS-31, OPS-35, OPS-36, R84): a restore from the
 * command line names the person it is made for and does nothing without one, and a backup or a restore
 * test names no person and logs the host and the account that ran it;
 * each prints what it did; the status shows the last good backup and the last tested restore, and fails
 * when the backup is stale; a restore goes only into a named empty database that is not the live one, and
 * says what the backup is before it starts; and a decryption writes the backup's contents to standard
 * output and never to a terminal.
 */
final class BackupCommandsTest extends BackupsTestCase
{
    public function test_run_restore_test_and_status_print_what_they_did(): void
    {
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'admin as makerhome'));
        $this->travelPastEveryRun();
        $before = ['backup' => $this->runsForNobody('backup'), 'restoreTest' => $this->runsForNobody('restoreTest')];

        [$runCode, $runPrinted] = $this->runCommand('mh:backup:run');
        [$testCode, $testPrinted] = $this->runCommand('mh:backup:restore-test');
        [$statusCode, $statusPrinted] = $this->runCommand('mh:backup:status');

        $this->assertSame([0, 0, 0], [$runCode, $testCode, $statusCode], $runPrinted.$testPrinted.$statusPrinted);
        $this->assertStringContainsString('Backed up the database.', $runPrinted);
        $this->assertStringContainsString("at {$this->destination} (", $runPrinted);
        $this->assertStringContainsString('The restore held.', $testPrinted);
        $this->assertStringContainsString('Last good backup: ', $statusPrinted);
        $this->assertStringContainsString('Last restore test: succeeded, ', $statusPrinted);
        $this->assertSame(['backup' => $before['backup'] + 3, 'restoreTest' => $before['restoreTest'] + 1], ['backup' => $this->runsForNobody('backup'), 'restoreTest' => $this->runsForNobody('restoreTest')], 'Neither names a person.');
        $ranBy = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => str_ends_with($entry['message'], ' from the command line')));
        $this->assertSame([['Backup run from the command line', ['host' => 'server-host', 'account' => 'admin as makerhome']], ['Restore test from the command line', ['host' => 'server-host', 'account' => 'admin as makerhome']]], array_map(static fn (array $entry): array => [$entry['message'], $entry['context']], $ranBy));

        $this->travel(3)->days();
        [$staleCode, $stalePrinted] = $this->runCommand('mh:backup:status');

        $this->assertSame(1, $staleCode);
        $this->assertStringContainsString('The backup is stale', $stalePrinted);
    }

    public function test_a_restore_goes_into_a_named_empty_database_and_says_what_the_backup_is_first(): void
    {
        $backup = $this->madeBackup();
        $forPerson = $this->ids->next()->value;
        $into = 'mh_restored_'.strtolower($this->ids->next()->value);
        $this->databaseCalled($into, 'CREATE');
        try {
            [$code, $printed] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--into' => $into, '--for' => $forPerson]);
            [$againCode, $again] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--into' => $into, '--for' => $forPerson]);
            config(['database.connections.restored' => [...DB::connection()->getConfig(), 'name' => 'restored', 'database' => $into]]);
            $migrations = DB::connection('restored')->table('migrations')->count();
            DB::purge('restored');
        } finally {
            $this->databaseCalled($into, 'DROP');
        }

        $this->assertSame(0, $code, $printed);
        $this->assertStringContainsString("Restoring {$backup->name}, a backup of the database made at ".$backup->startedAt->format('Y-m-d H:i:s')." UTC with backup key version 1, into {$into}.", $printed);
        $this->assertStringContainsString("was restored into {$into}.", $printed);
        $this->assertLessThan(strpos($printed, 'Restored.'), strpos($printed, 'Restoring '), 'What the backup is comes before the restore.');
        $this->assertSame(DB::table('migrations')->count(), $migrations);
        $this->assertSame(1, $againCode);
        $this->assertStringContainsString("The database {$into} is not empty, and a backup is restored only into an empty one.", $again);
        $this->assertSame([['restore', 'succeeded'], ['restore', 'failed']], DB::table('backup_runs')->where('for_person_id', $forPerson)->orderBy('id')->get(['type', 'outcome'])->map(static fn (object $row): array => [$row->type, $row->outcome])->all());
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_a_restore_refuses_the_live_database_one_that_does_not_exist_and_one_without_a_name(): void
    {
        $backup = $this->madeBackup();
        $forPerson = $this->ids->next()->value;
        $live = DB::connection()->getDatabaseName();

        [$liveCode, $livePrinted] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--into' => $live, '--for' => $forPerson]);
        [$missingCode, $missingPrinted] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--into' => 'mh_nothing_'.strtolower($this->ids->next()->value), '--for' => $forPerson]);
        [$unnamedCode, $unnamedPrinted] = $this->runCommand('mh:backup:restore', ['name' => $backup->name, '--for' => $forPerson]);

        $this->assertSame([1, 1, 1], [$liveCode, $missingCode, $unnamedCode]);
        $this->assertStringContainsString("The database {$live} is the live database, and a backup is never restored over it.", $livePrinted);
        $this->assertStringContainsString('Create it, empty, first.', $missingPrinted);
        $this->assertStringContainsString('give --into=<database>. Nothing was done.', $unnamedPrinted);
        $this->assertSame(2, DB::table('backup_runs')->where('for_person_id', $forPerson)->where('type', 'restore')->where('outcome', 'failed')->count());
    }

    public function test_decrypt_writes_the_dump_or_the_audit_copy_to_standard_output(): void
    {
        $backup = $this->madeBackup();
        $auditCopy = DB::table('backup_runs')->where('batch', $backup->batch)->where('contents', 'auditTrail')->value('name');
        $this->assertIsString($auditCopy);

        [$dumpCode, $dump] = $this->runCommand('mh:backup:decrypt', ['name' => $backup->name]);
        [$copyCode, $copy] = $this->runCommand('mh:backup:decrypt', ['name' => $auditCopy]);
        [$missingCode, $missing] = $this->runCommand('mh:backup:decrypt', ['name' => 'database-none.mhbk']);

        $this->assertSame([0, 0, 1], [$dumpCode, $copyCode, $missingCode]);
        $this->assertStringStartsWith('PGDMP', $dump);
        $lines = explode("\n", rtrim($copy, "\n"));
        $last = json_decode((string) end($lines), true);
        $this->assertIsArray($last);
        $this->assertSame(DB::table('backup_runs')->where('name', $auditCopy)->value('audit_last_sequence'), $last['sequence']);
        $this->assertStringContainsString('There is no backup named database-none.mhbk.', $missing);
        $this->assertTrue($this->log->has('info', 'A backup was decrypted to standard output'));
        $this->assertSame([], $this->temporaryBackupFiles());
    }

    public function test_decrypt_refuses_to_write_to_a_terminal(): void
    {
        if (! Process::isPtySupported()) {
            $this->markTestSkipped('This host cannot give a child process a terminal.');
        }
        $process = new Process([PHP_BINARY, 'artisan', 'mh:backup:decrypt', 'database-any.mhbk'], base_path());
        $process->setPty(true);

        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput().'|'.$process->getErrorOutput());
        $this->assertStringContainsString('which is a terminal here', $process->getOutput().$process->getErrorOutput());
        $this->assertFalse($this->log->has('info', 'A backup is being decrypted to standard output'));
    }

    public function test_decrypt_writes_its_log_to_the_error_stream_where_the_log_goes_to_standard_output(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', BackupsServiceProvider::DECRYPT_COMMAND, 'database-none.mhbk'], base_path(), ['MH_LOG_WRITE' => 'stdout']);
        $process->setInput('');

        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput(), 'Standard output carries the backup and nothing else.');
        $this->assertStringContainsString('A backup was not decrypted', $process->getErrorOutput(), 'The log line went to the error stream.');
    }

    /**
     * How many runs of a type name no person.
     *
     * @param  string  $type  `backup` or `restoreTest`.
     */
    private function runsForNobody(string $type): int
    {
        return DB::table('backup_runs')->whereNull('for_person_id')->where('type', $type)->count();
    }

    /**
     * A backup made now, which succeeded.
     */
    private function madeBackup(): BackupRunRecord
    {
        $this->travelPastEveryRun();
        $backup = $this->app->make(BackupMaker::class)->run();
        $this->assertSame(BackupOutcome::Succeeded, $backup->outcome, (string) $backup->detail);

        return $backup;
    }

    /**
     * Make or drop a database on the run's server, as an operator would.
     *
     * @param  string  $name  Its name.
     * @param  string  $statement  `CREATE` or `DROP`.
     */
    private function databaseCalled(string $name, string $statement): void
    {
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::statement($statement === 'CREATE' ? 'CREATE DATABASE "'.$name.'"' : 'DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)'));
    }
}
