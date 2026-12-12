<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\NamedLock;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Database\MigrationCatalogue;
use App\Support\Database\DatabaseFailure;
use App\Support\Database\DeferredRun;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Refusal;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\LostConnectionException;

/**
 * What the `mh db` commands share: the refusals by environment, the lock that lets one upgrade run at a
 * time, running Laravel's `migrate`, the folders of migrations a command is told about, and choosing a
 * migration by name.
 */
abstract class DatabaseCommand extends Command
{
    /** The lock held by whatever applies migrations: install, upgrade and reapply. */
    public const string UPGRADE_LOCK = 'database.upgrade';

    /** How long a second upgrade waits for the first before it gives up, in seconds. */
    public const float UPGRADE_WAIT_SECONDS = 600.0;

    /**
     * Refuse in production, saying why.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs.
     * @return bool Whether the command was refused.
     */
    protected function refusedInProduction(RuntimeEnvironment $environment): bool
    {
        if (! $environment->isProduction()) {
            return false;
        }
        $this->error("mh db {$this->words()} is for development and is refused in production ({$environment->name->value}).");

        return true;
    }

    /**
     * Register the folders given with `--path`, for commands that take it.
     *
     * @param  MigrationCatalogue  $catalogue  Where they are registered.
     * @param  array<array-key, ?string>  $given  What `--path` held.
     * @return bool Whether every folder was accepted.
     */
    protected function registerFolders(MigrationCatalogue $catalogue, array $given): bool
    {
        $added = $catalogue->addFolders(array_values(array_filter($given, 'is_string')));
        if ($added instanceof Refusal) {
            $this->error($added->message);

            return false;
        }

        return true;
    }

    /**
     * Hold the upgrade lock around some work, waiting for another upgrade to finish first.
     *
     * The lock lives in the connection's session, so while it is held the connection does not
     * reconnect: a session lost part way (between two migrations, say) stops the work, where a new
     * session would carry on without the lock while a second upgrade took it.
     *
     * @param  NamedLock  $locks  The lock.
     * @param  \Closure(): int  $work  The work, which gives the exit code.
     * @return int The work's exit code, or failure when the lock was not taken or its session was lost.
     */
    protected function holdingUpgradeLock(NamedLock $locks, \Closure $work): int
    {
        if (! $locks->acquireForSession(self::UPGRADE_LOCK, 0)) {
            $this->line('Another process is applying migrations; waiting for it to finish.');
            if (! $locks->acquireForSession(self::UPGRADE_LOCK, self::UPGRADE_WAIT_SECONDS)) {
                $this->error('Another process is still applying migrations; nothing was done.');

                return self::FAILURE;
            }
        }
        $connection = $this->laravel->make(ConnectionResolverInterface::class)->connection();
        try {
            return $connection instanceof AuditedConnection ? $connection->withoutReconnecting($work) : $work();
        } catch (LostConnectionException $lost) {
            $this->error("The database session that held the upgrade lock was lost, so the work stopped: {$lost->getMessage()} mh db status shows what applied.");

            return self::FAILURE;
        } finally {
            try {
                $locks->releaseForSession(self::UPGRADE_LOCK);
            } catch (\Throwable) {
                // A lost session took its lock with it, so there is nothing to release.
            }
        }
    }

    /**
     * Run Laravel's `migrate` as migration work, so the write guard lets its schema statements through
     * from the first: `migrate` makes its own record of migrations before Laravel says that migrating has
     * started. A migration that fails is caught here, so the caller still deals with what applied before
     * it.
     *
     * @param  MigrationWindow  $migrations  Opened for the run.
     * @param  array<string, mixed>  $parameters  More of `migrate`'s options.
     * @return ?string Null when every pending migration applied; otherwise what failed.
     */
    protected function migrate(MigrationWindow $migrations, array $parameters = []): ?string
    {
        try {
            $exitCode = $migrations->during(fn (): int => $this->call('migrate', ['--force' => true, ...$parameters]));
        } catch (\Throwable $failure) {
            return DatabaseFailure::describe($failure);
        } finally {
            // A migration that fails ends the migrator's run without its closing event.
            $migrations->close();
        }

        return $exitCode === self::SUCCESS ? null : "migrate ended with exit code {$exitCode}.";
    }

    /**
     * The one migration a person means: by the words given, or by asking on a terminal.
     *
     * @param  MigrationCatalogue  $catalogue  Matches the words.
     * @param  ?string  $given  The words given, or null when they were left out.
     * @param  list<string>  $among  The migrations to choose from, oldest first.
     * @param  string  $question  The question asked on a terminal.
     * @return ?string The migration's name, or null when it could not be known; the reason is printed.
     */
    protected function chooseMigration(MigrationCatalogue $catalogue, ?string $given, array $among, string $question): ?string
    {
        if ($given !== null && $given !== '') {
            $matches = $catalogue->matching($given, $among);
            if (count($matches) === 1) {
                return $matches[0];
            }
            if ($matches === []) {
                $this->error("No migration here matches '{$given}'.");

                return null;
            }
            if (! $this->input->isInteractive()) {
                $this->error("'{$given}' matches ".count($matches).' migrations; give more of the name: '.implode(', ', $matches));

                return null;
            }
            $among = $matches;
        }
        if (! $this->input->isInteractive()) {
            $this->error("Name the migration: mh db {$this->words()} <name>.");

            return null;
        }
        if ($among === []) {
            $this->error('There is no migration to choose.');

            return null;
        }
        $newest = array_slice(array_reverse($among), 0, 10);
        $chosen = $this->choice($question, $newest, 0);

        return is_string($chosen) ? $chosen : null;
    }

    /**
     * An argument as text: null when it was left out.
     *
     * @param  array<mixed>|string|bool|null  $given  The argument as artisan gives it.
     */
    protected static function text(array|string|bool|null $given): ?string
    {
        return is_string($given) ? $given : null;
    }

    /**
     * Print what a scheduling or a run said.
     *
     * @param  list<string>  $lines  The lines.
     */
    protected function printLines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->line('  '.$line);
        }
    }

    /**
     * The exit code for a run of deferred steps.
     *
     * @param  DeferredRun  $run  The run.
     */
    protected function exitCodeOf(DeferredRun $run): int
    {
        return $run->outcome->isSuccess() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The command's words after `mh db`, for messages.
     */
    private function words(): string
    {
        return substr((string) $this->getName(), strlen('mh:db:'));
    }
}
