<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Support\Backups\BackupRunRecord;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Command;

/**
 * What the `mh backup` commands share (docs/design.md OPS-14, OPS-31): a backup or a restore test made
 * from the command line names the person it is made for, with `--for=<person id>`, asked for on a
 * terminal and refused off one; and a run's row is printed the same way.
 */
abstract class BackupCommand extends Command
{
    /**
     * The person the run is for, from `--for` or asked; null when none was given, which is printed.
     */
    protected function forPerson(): ?PublicId
    {
        $given = $this->option('for');
        $text = is_string($given) ? trim($given) : '';
        if ($text === '' && $this->input->isInteractive()) {
            $answer = $this->ask('Who is this run made for? Their person id');
            $text = is_string($answer) ? trim($answer) : '';
        }
        if ($text === '') {
            $this->error('A run from the command line names the person it is made for: give --for=<person id>. Nothing was done.');

            return null;
        }
        $read = PublicId::fromText($text);
        if ($read instanceof Refusal) {
            $this->error('--for: '.$read->message.' Nothing was done.');

            return null;
        }

        return $read;
    }

    /**
     * Which code made a backup, from its sealed header, and what that asks of a restore: the code checked
     * out at that version, or the migrations that code had not yet brought applied, before the stored
     * files are put back or any other service starts.
     *
     * @param  EncryptedBackupReader  $reader  The backup, opened.
     */
    public static function codeVersion(EncryptedBackupReader $reader): string
    {
        return $reader->codeVersion === null
            ? 'The backup does not say which version of the code created it: run ./mh db status and apply what is pending before anything else starts.'
            : "It was created by the code at commit {$reader->codeVersion}: check that version out, or run ./mh db status and apply what is pending, before anything else starts.";
    }

    /**
     * When a run ended, and where its backup is, in one line.
     *
     * @param  BackupRunRecord  $run  The run.
     */
    public static function describe(BackupRunRecord $run): string
    {
        $where = $run->name === null ? '' : " {$run->name}, {$run->sizeBytes} bytes, at {$run->destination} ({$run->location}).";

        return $run->finishedAt->format('Y-m-d H:i:s').' UTC:'.$where;
    }
}
