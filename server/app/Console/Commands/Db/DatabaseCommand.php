<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Contracts\NamedLock;
use App\Services\Database\MigrationCatalogue;
use App\Support\Database\DeferredRun;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Command;

/**
 * What the `mh db` commands share: the refusals by environment, the lock that lets one upgrade run at a
 * time, the folders of migrations a command is told about, and choosing a migration by name.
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
        $this->error("mh db {$this->words()} is for development and is refused in production ({$environment->name}).");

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
        $folders = array_values(array_filter($given, 'is_string'));
        try {
            $catalogue->addFolders($folders);
        } catch (\InvalidArgumentException $failure) {
            $this->error($failure->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Hold the upgrade lock around some work, waiting for another upgrade to finish first.
     *
     * @param  NamedLock  $locks  The lock.
     * @param  \Closure(): int  $work  The work, which gives the exit code.
     * @return int The work's exit code, or failure when the lock was not taken.
     */
    protected function holdingUpgradeLock(NamedLock $locks, \Closure $work): int
    {
        if (! $locks->takeForSession(self::UPGRADE_LOCK, 0)) {
            $this->line('Another process is applying migrations; waiting for it to finish.');
            if (! $locks->takeForSession(self::UPGRADE_LOCK, self::UPGRADE_WAIT_SECONDS)) {
                $this->error('Another process is still applying migrations; nothing was done.');

                return self::FAILURE;
            }
        }
        try {
            return $work();
        } finally {
            $locks->releaseSession(self::UPGRADE_LOCK);
        }
    }

    /**
     * The one migration a person means: by the words given, or by asking on a terminal.
     *
     * @param  MigrationCatalogue  $catalogue  Matches the words.
     * @param  array<mixed>|string|bool|null  $given  The name argument as artisan gives it: a string, or null when it was left out.
     * @param  list<string>  $among  The migrations to choose from, oldest first.
     * @param  string  $question  The question asked on a terminal.
     * @return ?string The migration's name, or null when it could not be known; the reason is printed.
     */
    protected function chooseMigration(MigrationCatalogue $catalogue, array|string|bool|null $given, array $among, string $question): ?string
    {
        if (is_string($given) && $given !== '') {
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
