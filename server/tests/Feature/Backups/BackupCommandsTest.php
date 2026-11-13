<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use Illuminate\Support\Facades\DB;

/**
 * The `mh backup` commands (docs/design.md OPS-14, OPS-31, OPS-35, OPS-36): a backup or a restore test
 * from the command line names the person it is made for and does nothing without one; each prints what
 * it did; and the status shows the last good backup and the last tested restore, and fails when the
 * backup is stale.
 */
final class BackupCommandsTest extends BackupsTestCase
{
    public function test_a_run_from_the_command_line_names_the_person_it_is_for_or_does_nothing(): void
    {
        $before = DB::table('backup_runs')->count();

        [$withoutCode, $withoutPrinted] = $this->runCommand('mh:backup:run');
        [$wrongCode, $wrongPrinted] = $this->runCommand('mh:backup:restore-test', ['--for' => 'not-an-id']);

        $this->assertSame([1, 1], [$withoutCode, $wrongCode]);
        $this->assertStringContainsString('give --for=<person id>. Nothing was done.', $withoutPrinted);
        $this->assertStringContainsString('--for:', $wrongPrinted);
        $this->assertSame($before, DB::table('backup_runs')->count());
    }

    public function test_run_restore_test_and_status_print_what_they_did(): void
    {
        $forPerson = $this->ids->next()->value;
        $this->travelPastEveryRun();

        [$runCode, $runPrinted] = $this->runCommand('mh:backup:run', ['--for' => $forPerson]);
        [$testCode, $testPrinted] = $this->runCommand('mh:backup:restore-test', ['--for' => $forPerson]);
        [$statusCode, $statusPrinted] = $this->runCommand('mh:backup:status');

        $this->assertSame([0, 0, 0], [$runCode, $testCode, $statusCode], $runPrinted.$testPrinted.$statusPrinted);
        $this->assertStringContainsString('Backed up the database.', $runPrinted);
        $this->assertStringContainsString("at {$this->destination} (", $runPrinted);
        $this->assertStringContainsString('The restore held.', $testPrinted);
        $this->assertStringContainsString('Last good backup: ', $statusPrinted);
        $this->assertStringContainsString('Last restore test: succeeded, ', $statusPrinted);
        $this->assertSame(2, DB::table('backup_runs')->where('for_person_id', $forPerson)->where('kind', 'backup')->count());
        $this->assertSame(1, DB::table('backup_runs')->where('for_person_id', $forPerson)->where('kind', 'restoreTest')->count());

        $this->travel(3)->days();
        [$staleCode, $stalePrinted] = $this->runCommand('mh:backup:status');

        $this->assertSame(1, $staleCode);
        $this->assertStringContainsString('The backup is stale', $stalePrinted);
    }
}
