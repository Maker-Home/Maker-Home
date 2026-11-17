<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * PostgreSQL's own tools for a backup and its restore (docs/design.md OPS-3, OPS-35, D156): `pg_dump`,
 * which writes the database in its custom format, and `pg_restore`, which reads it back.
 *
 * Each tool is looked for in the folders it is given, in order, and refused plainly when it is in none.
 * A tool runs as a child process with pipes on all three of its streams, and its output is handed on as
 * it comes, so neither the dump nor the restore is ever a file of plain bytes: the dump goes straight
 * into the encrypting writer and the restore is fed straight from the decrypting reader. The database's
 * password reaches the child in its environment alone, never on its command line, where any account on
 * the host could read it. A failure says the first line the tool wrote to its error stream and nothing
 * more: the lines after it (`DETAIL`, `CONTEXT`, `HINT`, `Command was`) can quote a row's values, a key or
 * a line of the data, and what a failure says reaches the row of `backup_runs`, the log, the alert and
 * the terminal (LOG-3). The rest of what the tool wrote is kept nowhere.
 */
final readonly class PostgresTools
{
    /** The most of a tool's error stream read before its first line is taken. */
    private const int ERROR_TEXT_BYTES = 4000;

    /** The longest first line of a tool's error stream a failure says. */
    private const int ERROR_LINE_BYTES = 300;

    /** The most bytes read from a pipe at once. */
    private const int READ_BYTES = 65536;

    /** How long one wait for a pipe lasts before the loop looks again, in seconds. */
    private const int WAIT_SECONDS = 5;

    /**
     * @param  list<string>  $folders  Where the tools are looked for, in order.
     */
    public function __construct(private array $folders) {}

    /**
     * Where a tool is.
     *
     * @param  string  $tool  `pg_dump` or `pg_restore`.
     * @return string|Refusal Its path; a refusal with code `unavailable` when it is in none of the folders.
     */
    public function find(string $tool): string|Refusal
    {
        foreach ($this->folders as $folder) {
            $path = rtrim($folder, '/').'/'.$tool;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return new Refusal(
            RefusalCode::Unavailable,
            "{$tool} is not installed here, so no backup can be created or restored.",
            "{$tool} was looked for in the folders of PATH and in PostgreSQL's own. Install PostgreSQL's client tools (the server's image has them: postgresql-client).",
        );
    }

    /**
     * Dump one database in the custom format, as it stood in an exported snapshot, handing each piece
     * of the dump on as it comes.
     *
     * @param  string  $pgDump  The tool's path.
     * @param  DatabaseAddress  $database  The database.
     * @param  string  $snapshot  The snapshot `pg_export_snapshot()` gave, in a transaction still open.
     * @param  \Closure(string): void  $onBytes  Takes each piece of the dump, in order.
     *
     * @throws BackupFailure When the tool cannot start or does not succeed.
     */
    public function dump(string $pgDump, DatabaseAddress $database, string $snapshot, \Closure $onBytes): void
    {
        $this->run('pg_dump', [
            $pgDump, '--format=custom', '--no-password', '--snapshot='.$snapshot,
            '--host='.$database->host, '--port='.$database->port, '--username='.$database->username, '--dbname='.$database->database,
        ], $database, null, $onBytes);
    }

    /**
     * Restore a dump in the custom format into an empty database, fed a piece at a time.
     *
     * @param  string  $pgRestore  The tool's path.
     * @param  DatabaseAddress  $database  The empty database.
     * @param  \Closure(): ?string  $nextBytes  Gives the next piece of the dump, and null once it is all given.
     *
     * @throws BackupFailure When the tool cannot start or does not succeed.
     */
    public function restore(string $pgRestore, DatabaseAddress $database, \Closure $nextBytes): void
    {
        $this->run('pg_restore', [
            $pgRestore, '--no-owner', '--no-privileges', '--exit-on-error', '--single-transaction', '--no-password',
            '--host='.$database->host, '--port='.$database->port, '--username='.$database->username, '--dbname='.$database->database,
        ], $database, $nextBytes, static function (string $bytes): void {});
    }

    /**
     * Run a tool with pipes on its three streams until it ends, feeding its input and handing on its
     * output.
     *
     * @param  string  $tool  The tool's name, for messages.
     * @param  list<string>  $command  The command and its arguments.
     * @param  DatabaseAddress  $database  Whose password the child is given.
     * @param  ?\Closure(): ?string  $input  Gives its input a piece at a time; null for none.
     * @param  \Closure(string): void  $onOutput  Takes its standard output.
     *
     * @throws BackupFailure When it cannot start, or ends with anything but success.
     */
    private function run(string $tool, array $command, DatabaseAddress $database, ?\Closure $input, \Closure $onOutput): void
    {
        $environment = ['PGPASSWORD' => $database->password(), 'PGCONNECT_TIMEOUT' => '30', 'LC_ALL' => 'C'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        if (! is_resource($process)) {
            throw new BackupFailure("{$tool} could not be started.");
        }
        $errors = '';
        try {
            $this->pump($pipes, $input, $onOutput, $errors);
        } catch (\Throwable $failure) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);

            throw $failure;
        }
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            $said = self::firstLine($errors);
            throw new BackupFailure("{$tool} ended with exit code {$exitCode}".($said === '' ? '.' : ': '.$said));
        }
    }

    /**
     * The first line a tool wrote to its error stream that is not blank, cut short.
     *
     * @param  string  $errors  What it wrote there.
     */
    public static function firstLine(string $errors): string
    {
        foreach (preg_split('/\R/', $errors) ?: [] as $line) {
            if (trim($line) !== '') {
                return mb_strcut(trim($line), 0, self::ERROR_LINE_BYTES, 'UTF-8');
            }
        }

        return '';
    }

    /**
     * Move bytes through a running tool's pipes until its output ends and its input is all given.
     *
     * @param  array<int, resource>  $pipes  Its input, output and error streams.
     * @param  ?\Closure(): ?string  $input  Gives its input; null for none.
     * @param  \Closure(string): void  $onOutput  Takes its output.
     * @param  string  $errors  Gathers what it writes to its error stream.
     *
     * @throws BackupFailure When a pipe cannot be waited on.
     */
    private function pump(array $pipes, ?\Closure $input, \Closure $onOutput, string &$errors): void
    {
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $inputOpen = $input !== null;
        if ($inputOpen) {
            stream_set_blocking($pipes[0], false);
        } else {
            fclose($pipes[0]);
        }
        $pending = '';
        while ($open !== [] || $inputOpen) {
            if ($inputOpen && $pending === '') {
                $next = $input();
                if ($next === null) {
                    fclose($pipes[0]);
                    $inputOpen = false;
                } else {
                    $pending = $next;
                }
            }
            $read = array_values($open);
            $write = $inputOpen && $pending !== '' ? [$pipes[0]] : [];
            $except = null;
            if ($read === [] && $write === []) {
                continue;
            }
            if (stream_select($read, $write, $except, self::WAIT_SECONDS) === false) {
                throw new BackupFailure('The pipes to a PostgreSQL tool could not be waited on.');
            }
            foreach ($read as $pipe) {
                $stream = array_search($pipe, $open, true);
                $bytes = fread($pipe, self::READ_BYTES);
                if ($bytes === false || ($bytes === '' && feof($pipe))) {
                    fclose($pipe);
                    unset($open[$stream]);

                    continue;
                }
                if ($stream === 1) {
                    $onOutput($bytes);
                } elseif (strlen($errors) < self::ERROR_TEXT_BYTES) {
                    $errors = substr($errors.$bytes, 0, self::ERROR_TEXT_BYTES);
                }
            }
            if ($write !== []) {
                // A tool that stops reading has failed; its exit code and its error text say why.
                $written = @fwrite($pipes[0], $pending);
                if ($written === false || ($written === 0 && feof($pipes[0]))) {
                    fclose($pipes[0]);
                    $inputOpen = false;
                    $pending = '';
                } else {
                    $pending = substr($pending, $written);
                }
            }
        }
    }
}
