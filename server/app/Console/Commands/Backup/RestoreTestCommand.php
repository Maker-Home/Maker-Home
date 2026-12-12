<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\OperatorDetails;
use App\Contracts\RandomSource;
use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\RestoreKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Psr\Log\LoggerInterface;

/**
 * `mh backup restore-test`: take a backup back from the destination, decrypt it, restore it into a
 * scratch database, check it there and drop it (docs/design.md OPS-35, OPS-30). The newest good backup
 * of the database, or the one named. The weekly test is the same, made by the scheduler, and like it names
 * no person (OPS-31).
 *
 * The keys are the server's own unless the sealed copies are given, to prove them (OPS-30): typed at the
 * terminal with `--ask-keys`, or read from a file with `--keys-from`, which holds lines of the
 * environment's form (`MH_BACKUP_KEY=`, `MH_BACKUP_KEY_PREVIOUS=`, `MH_ENCRYPTION_KEY=`,
 * `MH_ENCRYPTION_KEY_PREVIOUS=`; blank lines and lines starting with `#` are skipped). A key left out is
 * the environment's. The detail says which keys were proven.
 *
 *     mh backup restore-test
 *     mh backup restore-test <backup name>
 *     mh backup restore-test --ask-keys
 *     mh backup restore-test --keys-from=<file of keys>
 */
#[Signature('mh:backup:restore-test
    {name? : The backup to restore, by its name; the newest successful one when left out}
    {--ask-keys : Ask for the backup key and the master key to prove, in place of the environment\'s}
    {--keys-from= : A file holding the backup key and the master key to prove, in the environment\'s form}')]
#[Description('Restore a backup into a scratch database and check it')]
final class RestoreTestCommand extends BackupCommand
{
    /** The lines a file of keys may hold. */
    private const array KEY_LINES = ['MH_BACKUP_KEY', 'MH_BACKUP_KEY_PREVIOUS', 'MH_ENCRYPTION_KEY', 'MH_ENCRYPTION_KEY_PREVIOUS'];

    /**
     * Test a restore.
     *
     * @param  RestoreTester  $tester  Tests it.
     * @param  RandomSource  $random  The given master keys' keyring's random source.
     * @param  OperatorDetails  $operator  Where the command was run from.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(RestoreTester $tester, RandomSource $random, OperatorDetails $operator, LoggerInterface $log): int
    {
        if (! $this->ranBy($operator, $log, 'Restore test')) {
            return self::FAILURE;
        }
        $given = $this->givenKeys($random);
        if ($given === false) {
            return self::FAILURE;
        }
        $name = $this->argument('name');
        $run = $tester->test(is_string($name) && $name !== '' ? $name : null, given: $given);
        if ($run->outcome === BackupOutcome::Failed) {
            $this->error('The restore test failed: '.$run->detail);

            return self::FAILURE;
        }
        $this->info('The restore held. '.self::describe($run));
        $this->line('  '.$run->detail);

        return self::SUCCESS;
    }

    /**
     * The keys given for the test: asked for, read from a file, or none.
     *
     * @param  RandomSource  $random  The keyring's random source.
     * @return RestoreKeys|false|null Null for none given; false when what was given is not keys, which is
     *                                printed.
     */
    private function givenKeys(RandomSource $random): RestoreKeys|false|null
    {
        $file = $this->option('keys-from');
        $texts = [];
        if (is_string($file) && $file !== '') {
            $lines = @file($file, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                $this->error("The file of keys {$file} could not be read. Nothing was done.");

                return false;
            }
            foreach ($lines as $number => $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $parts = explode('=', $line, 2);
                if (count($parts) !== 2 || ! in_array($parts[0], self::KEY_LINES, true)) {
                    $this->error('Line '.($number + 1).' of the file of keys is not one of '.implode('=, ', self::KEY_LINES).'=. Nothing was done.');

                    return false;
                }
                $texts[$parts[0]] = trim($parts[1], " \"'");
            }
        } elseif ($this->option('ask-keys') === true) {
            foreach (['MH_BACKUP_KEY' => 'The backup key to prove, then any retired ones, comma-separated (blank for the environment\'s)', 'MH_ENCRYPTION_KEY' => 'The master key to prove, then any retired ones, comma-separated (blank for the environment\'s)'] as $variable => $question) {
                $answer = $this->secret($question);
                $texts[$variable] = is_string($answer) ? $answer : '';
            }
        } else {
            return null;
        }
        $join = static fn (string $current, string $previous): string => implode(',', array_filter([trim($texts[$current] ?? ''), trim($texts[$previous] ?? '')], static fn (string $text): bool => $text !== ''));
        try {
            $keys = RestoreKeys::fromText($join('MH_BACKUP_KEY', 'MH_BACKUP_KEY_PREVIOUS'), $join('MH_ENCRYPTION_KEY', 'MH_ENCRYPTION_KEY_PREVIOUS'), $random);
        } catch (\InvalidArgumentException $wrong) {
            $this->error($wrong->getMessage().' Nothing was done.');

            return false;
        }

        return $keys->isEmpty() ? null : $keys;
    }
}
