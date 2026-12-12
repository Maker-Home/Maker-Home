<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The npm half of `mh lint`'s check of the dependencies (docs/design.md SEC-27): the audit of the browser
 * tests' locked packages, made where npm is, for an artisan that runs where it is not.
 *
 * The server's container has no npm, and artisan runs there on a developer's machine without the
 * server's PHP. So when artisan is handed to the container, or runs here on a machine with no npm, the
 * front runs `npm audit` itself first: with this machine's npm where it has one, and otherwise in the
 * Playwright container, which holds the browser tests' packages. What npm wrote is put in a file under
 * the browser tests' own runs folder, which every container mounts and git ignores, and artisan is
 * handed the file with `--npm-report`; the file is removed once artisan has ended. Where npm could not be
 * run in either place no report is handed, and artisan says in its one line that the browser tests'
 * packages were not checked, and fails.
 *
 * The front alone decides which kept reports are fresh ({@see KeptAudits}). For `mh lint` as a whole it
 * names each fresh one to artisan with `--kept=<audit>`, which artisan reads as given, and runs no npm
 * audit where the browser tests' is among them; `mh lint dependencies` alone is named none and always asks.
 */
final readonly class BrowserTestsAudit
{
    /** The artisan commands that check the dependencies. */
    public const array COMMANDS = ['mh:lint', 'mh:lint:dependencies'];

    /** The artisan command that reads a kept report in place of asking. */
    public const string READS_KEPT = 'mh:lint';

    /** The option artisan is named a fresh kept report by, once for each. */
    public const string KEPT_OPTION = '--kept';

    /** The option artisan takes the report by. */
    public const string OPTION = '--npm-report';

    /** The browser tests' folder, from the checkout's root. */
    public const string FOLDER = 'tests/e2e';

    /** Where a report is put, from the checkout's root: the browser tests' runs folder, which git ignores. */
    public const string REPORTS = 'tests/e2e/runs';

    /** The Playwright service, as the compose files name it. */
    public const string SERVICE = 'mh-playwright';

    /** The audit, as npm is told it: the lock file alone, nothing installed. */
    public const array AUDIT = ['npm', 'audit', '--json', '--package-lock-only'];

    /**
     * @param  Workplace  $workplace  Where artisan runs, and the checkout's root.
     * @param  ProcessRunner  $processes  How npm and docker compose are run.
     * @param  HostDetails  $host  The account a container runs as.
     * @param  KeptAudits  $kept  The reports kept for a day.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private HostDetails $host,
        private KeptAudits $kept,
    ) {}

    /**
     * The audits whose kept reports are fresh, for an artisan command that reads kept reports: the one
     * judgment of their age, which artisan takes as given.
     *
     * @param  string  $artisanCommand  The artisan command about to run, such as `mh:lint`.
     * @return list<string> The audits, keys of {@see KeptAudits::LOCK_FILES}.
     */
    public function keptFor(string $artisanCommand): array
    {
        if ($artisanCommand !== self::READS_KEPT) {
            return [];
        }

        return array_values(array_filter(array_keys(KeptAudits::LOCK_FILES), fn (string $audit): bool => $this->kept->fresh($audit) !== null));
    }

    /**
     * The report to hand an artisan command, made where npm is, when that command checks the
     * dependencies and runs where npm is not.
     *
     * @param  string  $artisanCommand  The artisan command about to run, such as `mh:lint`.
     * @param  list<string>  $kept  The audits whose fresh kept reports artisan is named ({@see keptFor()}).
     * @return ?string The report's file from the server's folder, as artisan reads it here and in the
     *                 container alike; null when none is needed, the kept one is fresh, or npm could be
     *                 run nowhere.
     *
     * @throws \RuntimeException When this is already the server container and it lacks the driver.
     */
    public function reportFor(string $artisanCommand, array $kept = []): ?string
    {
        if (! in_array($artisanCommand, self::COMMANDS, true) || in_array('browserTests', $kept, true)) {
            return null;
        }
        $npmHere = $this->processes->capture(['npm', '--version'], $this->workplace->root)->exitCode === 0;
        if ($npmHere && ! $this->workplace->usesContainer()) {
            return null;
        }
        $report = $npmHere
            ? $this->processes->capture(self::AUDIT, $this->workplace->root.'/'.self::FOLDER)
            : $this->processes->capture($this->inPlaywright(), $this->workplace->root);
        // npm audit ends with 1 when it reports a vulnerability; what it wrote is the answer either way.
        if (! str_starts_with(ltrim($report->output), '{')) {
            return null;
        }
        $folder = $this->workplace->root.'/'.self::REPORTS;
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            return null;
        }
        $name = 'npmAudit'.bin2hex(random_bytes(8)).'.json';
        if (file_put_contents($folder.'/'.$name, $report->output) === false) {
            return null;
        }

        return '../'.self::REPORTS.'/'.$name;
    }

    /**
     * Remove a report once artisan has read it.
     *
     * @param  string  $report  The report's file from the server's folder, as {@see reportFor()} gave it.
     */
    public function remove(string $report): void
    {
        @unlink($this->workplace->root.'/'.self::REPORTS.'/'.basename($report));
    }

    /**
     * The audit as run in the Playwright container, as the account at the terminal, so it reads the
     * checkout as that account does and writes nothing of its own.
     *
     * @return list<string>
     */
    private function inPlaywright(): array
    {
        $words = ['run', '--rm', '--no-deps', '-T'];
        $account = $this->host->userAndGroup();
        if ($account !== null) {
            array_push($words, '--user', $account);
        }
        array_push($words, '-e', 'HOME=/tmp', '-e', 'NPM_CONFIG_UPDATE_NOTIFIER=false', '-w', Workplace::CONTAINER_ROOT.'/'.self::FOLDER, self::SERVICE, ...self::AUDIT);

        return $this->workplace->compose($words);
    }
}
