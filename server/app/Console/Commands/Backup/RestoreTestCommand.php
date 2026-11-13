<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\RestoreTester;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh backup restore-test`: take a backup back from the destination, decrypt it, restore it into a
 * scratch database of its own, check it there and drop it (docs/design.md OPS-35, OPS-30). The newest
 * good backup of the database, or the one named. The weekly test is the same, made by the scheduler.
 *
 *     mh backup restore-test --for=<person id>
 *     mh backup restore-test <backup name> --for=<person id>
 */
#[Signature('mh:backup:restore-test
    {name? : The backup to restore, by its name; the newest good one when left out}
    {--for= : The id of the person the test is made for}')]
#[Description('Restore a backup into a scratch database and check it')]
final class RestoreTestCommand extends BackupCommand
{
    /**
     * Test a restore.
     *
     * @param  RestoreTester  $tester  Tests it.
     */
    public function handle(RestoreTester $tester): int
    {
        $forPerson = $this->forPerson();
        if ($forPerson === null) {
            return self::FAILURE;
        }
        $name = $this->argument('name');
        $run = $tester->test(is_string($name) && $name !== '' ? $name : null, $forPerson);
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('The restore test failed: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('The restore held. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }
}
