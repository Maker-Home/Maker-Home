<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Contracts\Capabilities\StoredBackup;
use App\Services\Backups\BackupDecrypter;
use App\Services\Backups\BackupLibrary;
use App\Support\Backups\EncryptedBackupReader;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * `mh backup decrypt`: write a backup's decrypted contents, taken back from the destination, to standard
 * output (docs/design.md OPS-35, R84): the dump of the database in `pg_dump`'s custom format, for
 * `pg_restore` or `pg_restore --list`, or the copy of the audit trail as one line of JSON for each entry.
 * It refuses to write to a terminal, which the bytes would only scramble. What the backup holds and when it
 * was made are said on the error stream before the first byte, and that it ran is logged. It changes
 * nothing, so it names nobody.
 *
 *     mh backup decrypt <backup name> > database.dump
 *     mh backup decrypt <audit copy name> | grep '"record_type":"person"'
 */
#[Signature('mh:backup:decrypt
    {name : The backup to decrypt, by its name}')]
#[Description('Write a backup\'s decrypted contents to standard output')]
final class DecryptCommand extends Command
{
    /**
     * Decrypt.
     *
     * @param  BackupDecrypter  $decrypter  Reads the backup.
     */
    public function handle(BackupDecrypter $decrypter): int
    {
        $out = $this->output->getOutput();
        $errors = $out instanceof ConsoleOutputInterface ? $out->getErrorOutput() : null;
        if (self::isTerminal($out)) {
            ($errors ?? $out)->writeln('<error>The decrypted backup is written to standard output, which is a terminal here: send it to a file or a program, as in mh backup decrypt <name> > file. Nothing was done.</error>');

            return self::FAILURE;
        }
        $done = $decrypter->decrypt(
            $this->argument('name'),
            static function (EncryptedBackupReader $reader, StoredBackup $backup) use ($errors): void {
                $errors?->writeln('Decrypting '.$backup->name.', a backup of the '.BackupLibrary::words($reader->type).' created at '.CarbonImmutable::instance($reader->madeAt)->format('Y-m-d H:i:s').' UTC with backup key version '.$reader->keyVersion.'.');
            },
            static function (string $bytes) use ($out): void {
                $out->write($bytes, false, OutputInterface::OUTPUT_RAW);
            },
        );
        if ($done instanceof Refusal) {
            ($errors ?? $out)->writeln('<error>The backup was not decrypted: '.$done->message.'</error>');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Whether an output is a terminal.
     *
     * @param  OutputInterface  $output  The command's standard output.
     */
    public static function isTerminal(OutputInterface $output): bool
    {
        return $output instanceof StreamOutput && stream_isatty($output->getStream());
    }
}
