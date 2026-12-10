<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\Factory;
use Symfony\Component\Process\Exception\ProcessStartFailedException;

/**
 * `mh lint dependencies`: the pinned dependencies checked for known vulnerabilities (docs/design.md
 * SEC-27), from their lock files as committed: the server's and the frontend's Composer packages with
 * `composer audit`, and the browser tests' npm packages with `npm audit`. Each reported advisory fails
 * the check unless {@see AcceptedAdvisories} accepts it for that package, where its reason is written;
 * an accepted one is still shown, and an acceptance that matches nothing is reported to be removed.
 *
 * The advisory databases are asked over the network once a day. The front alone judges which kept reports
 * are fresh, less than a day old for the lock files as they are now, and names each with `--kept=<audit>`
 * for `mh lint`; an audit named is read from its kept report as given, never judged for its age again, and
 * one not named asks ({@see KeptReports}). `mh lint dependencies` alone is named none and always asks. Every report the databases answer is
 * kept, and a kept report is judged as a fresh one is, so one that found an advisory still fails. A check
 * that cannot run or whose answer cannot be read fails, and says why, and nothing of it is kept: a check
 * that passes when it could not look would say nothing is wrong when nobody knows. So does an advisory Composer set aside itself, by an `audit` block in a
 * `composer.json`, and a package source it could not reach: the one place an advisory is accepted is
 * {@see AcceptedAdvisories}, with its reason. A lock file or a frontend that is not there fails too, since
 * nothing was checked.
 *
 * The server's container has no `npm`, and that is where `mh lint` usually runs. So `mh` runs the npm
 * audit where npm is, on the developer's machine or in the Playwright container, which holds the
 * browser tests' packages, and hands its report here as a file (`--npm-report`), which is judged as
 * npm's own answer would be. Where npm is neither here nor given by a report, the browser tests'
 * packages are not checked, and the command says so in one line and fails: it never says they are
 * clean.
 */
#[Signature('mh:lint:dependencies {--npm-report= : A file holding the report of npm audit --json --package-lock-only for the browser tests, made where npm is; from the server\'s folder or whole} {--kept=* : An audit whose kept report the front found fresh, read in place of asking: server, frontend or browserTests}')]
#[Description('Check the dependencies for known vulnerabilities')]
final class DependenciesCommand extends Command
{
    /** The browser tests' packages, from the server's folder. */
    public const string BROWSER_TESTS = '../tests/e2e';

    /** The parts of Composer's report that say something was not judged here, and what each means. */
    private const array SET_ASIDE = [
        'ignored-advisories' => 'advisories set aside by an audit block in composer.json',
        'unreachable-repositories' => 'package sources it could not reach',
    ];

    /** How long one audit may take, in seconds: each asks a database over the network. */
    private const int TIMEOUT_SECONDS = 180;

    /** @var array<string, true> The accepted advisories that matched, by id. */
    private array $matched = [];

    /** The reports kept for a day; null until the command runs. */
    private ?KeptReports $kept = null;

    /** @var list<string> The audits whose kept reports are read as given in place of asking. */
    private array $readsKept = [];

    /** The advisories the project has accepted. */
    private AcceptedAdvisories $accepted;

    /**
     * Run each audit and judge what it reports.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  FrontendCheckout  $frontend  The frontend's folder.
     * @param  KeptReports  $kept  The reports kept for a day.
     * @param  AcceptedAdvisories  $accepted  The advisories the project has accepted.
     */
    public function handle(Factory $processes, FrontendCheckout $frontend, KeptReports $kept, AcceptedAdvisories $accepted): int
    {
        $this->matched = [];
        $this->accepted = $accepted;
        $this->kept = $kept;
        $this->readsKept = array_values(array_filter((array) $this->option('kept'), is_string(...)));
        $failed = ! $this->judge('The server', $this->composerAdvisories($processes, $this->laravel->basePath(), 'server'));
        $failed = ! $this->judge('The frontend', $frontend->isPresent()
            ? $this->composerAdvisories($processes, $frontend->path, 'frontend')
            : 'there is no composer.json in '.FrontendCheckout::FOLDER.', so its packages could not be read.') || $failed;
        $browserTests = $this->laravel->basePath(self::BROWSER_TESTS);
        $report = $this->option('npm-report');
        $keptNpm = in_array('browserTests', $this->readsKept, true) ? $kept->audits->text('browserTests') : null;
        $failed = ! $this->judge('The browser tests', match (true) {
            ! is_file($browserTests.'/package-lock.json') => 'there is no package-lock.json in tests/e2e, so their packages could not be read.',
            $keptNpm !== null => $this->npmReport($keptNpm, 'a report kept', trim($keptNpm)),
            is_string($report) && $report !== '' => $this->reportedNpmAdvisories($report),
            default => $this->npmAdvisories($processes, $browserTests),
        }) || $failed;
        foreach (array_diff_key($accepted->accepted, $this->matched) as $id => $acceptance) {
            $this->warn("Accepted but no longer reported: {$id} ({$acceptance['package']}). Remove it from AcceptedAdvisories.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Print what one audit found and say whether it passes.
     *
     * @param  string  $label  Whose packages.
     * @param  list<array{package: string, ids: list<string>, title: string, link: string}>|string  $found  The advisories, or why the audit could not be read.
     */
    private function judge(string $label, array|string $found): bool
    {
        if (is_string($found)) {
            $this->error("{$label}: the dependencies could not be checked: {$found}");

            return false;
        }
        $refused = 0;
        foreach ($found as $advisory) {
            $name = "{$advisory['package']}: {$advisory['title']} ({$advisory['link']})";
            if ($this->accepted->accepts($advisory['package'], $advisory['ids'])) {
                foreach ($advisory['ids'] as $id) {
                    $this->matched[$id] = true;
                }
                $this->line("{$label}: accepted, see AcceptedAdvisories: {$name}");

                continue;
            }
            $refused++;
            $this->error("{$label}: a known vulnerability: {$name}");
        }
        if ($refused === 0) {
            $this->info("{$label}: no known vulnerability that is not accepted.");
        }

        return $refused === 0;
    }

    /**
     * The advisories `composer audit` reports for one folder's lock file.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  string  $folder  The folder of the `composer.json`.
     * @param  string  $audit  Whose packages, as the report is kept: `server` or `frontend`.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function composerAdvisories(Factory $processes, string $folder, string $audit): array|string
    {
        $kept = in_array($audit, $this->readsKept, true) ? $this->kept?->audits->text($audit) : null;
        if ($kept !== null) {
            return $this->composerReport($kept, 'the report of composer audit kept could not be read.');
        }
        $result = $this->runAudit($processes, $folder, ['composer', 'audit', '--locked', '--format=json', '--no-interaction', '--abandoned=ignore']);
        if (is_string($result)) {
            return $result;
        }
        $found = $this->composerReport($result->output(), 'composer audit gave no report (exit code '.($result->exitCode() ?? 'none').'): '.trim($result->errorOutput() ?: $result->output()));
        if (is_array($found)) {
            $this->kept?->audits->keep($audit, $result->output());
        }

        return $found;
    }

    /**
     * The advisories in what `composer audit --format=json` wrote.
     *
     * @param  string  $output  What it wrote.
     * @param  string  $unread  Why it could not be read, where it is no report.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function composerReport(string $output, string $unread): array|string
    {
        $report = json_decode($output, true);
        if (! is_array($report) || ! isset($report['advisories']) || ! is_array($report['advisories'])) {
            return $unread;
        }
        foreach (self::SET_ASIDE as $part => $why) {
            if (isset($report[$part]) && $report[$part] !== []) {
                return "composer audit reports {$why} ({$part}: ".json_encode($report[$part], JSON_UNESCAPED_SLASHES).'). An advisory is accepted in AcceptedAdvisories alone, and a source that cannot be reached is not checked.';
            }
        }
        $found = [];
        foreach ($report['advisories'] as $package => $advisories) {
            foreach (is_array($advisories) ? $advisories : [] as $advisory) {
                if (! is_array($advisory)) {
                    continue;
                }
                $link = is_string($advisory['link'] ?? null) ? $advisory['link'] : '';
                $ids = array_values(array_filter([
                    is_string($advisory['advisoryId'] ?? null) ? $advisory['advisoryId'] : null,
                    is_string($advisory['cve'] ?? null) ? $advisory['cve'] : null,
                    self::githubId($link),
                ]));
                $found[] = ['package' => (string) $package, 'ids' => $ids, 'title' => is_string($advisory['title'] ?? null) ? $advisory['title'] : 'an advisory', 'link' => $link];
            }
        }

        return $found;
    }

    /**
     * The advisories `npm audit` reports for one folder's lock file, without installing anything.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  string  $folder  The folder of the `package-lock.json`.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read: npm missing among the reasons.
     */
    private function npmAdvisories(Factory $processes, string $folder): array|string
    {
        $npm = $this->runAudit($processes, $folder, ['npm', '--version']);
        if (is_string($npm) || ! $npm->successful()) {
            return 'npm is not on this machine and no report of npm audit was given, so their packages were not checked (mh lint makes one where npm is: on this machine or in the Playwright container).';
        }
        $result = $this->runAudit($processes, $folder, ['npm', 'audit', '--json', '--package-lock-only']);
        if (is_string($result)) {
            return $result;
        }

        return $this->keptNpmReport($result->output(), 'exit code '.($result->exitCode() ?? 'none'), trim($result->errorOutput() ?: $result->output()));
    }

    /**
     * The advisories in a report of `npm audit` made elsewhere and handed over as a file.
     *
     * @param  string  $path  The file, from the server's folder or whole.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function reportedNpmAdvisories(string $path): array|string
    {
        $file = str_starts_with($path, '/') ? $path : $this->laravel->basePath($path);
        $text = is_file($file) ? file_get_contents($file) : false;
        if ($text === false) {
            return "the report of npm audit named by --npm-report, {$path}, could not be read.";
        }

        return $this->keptNpmReport($text, 'a report handed over', trim($text));
    }

    /**
     * The advisories in a report of `npm audit` just asked, which is kept where it could be read.
     *
     * @param  string  $output  What it wrote.
     * @param  string  $how  How it ended, for the reason it could not be read.
     * @param  string  $otherwise  What to show when it is no report.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function keptNpmReport(string $output, string $how, string $otherwise): array|string
    {
        $found = $this->npmReport($output, $how, $otherwise);
        if (is_array($found)) {
            $this->kept?->audits->keep('browserTests', $output);
        }

        return $found;
    }

    /**
     * The advisories in what `npm audit --json` wrote: a report that names its version and says it checked
     * at least one package, `metadata.dependencies.total`; any other is no report.
     *
     * @param  string  $output  What it wrote.
     * @param  string  $how  How it ended, for the reason it could not be read.
     * @param  string  $otherwise  What to show when it is no report.
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function npmReport(string $output, string $how, string $otherwise): array|string
    {
        $report = json_decode($output, true);
        if (! is_array($report) || ! isset($report['vulnerabilities']) || ! is_array($report['vulnerabilities'])) {
            $error = is_array($report) && is_array($report['error'] ?? null) && is_string($report['error']['summary'] ?? null) ? $report['error']['summary'] : $otherwise;

            return "npm audit gave no report ({$how}): ".$error;
        }
        $total = is_array($report['metadata'] ?? null) && is_array($report['metadata']['dependencies'] ?? null) ? ($report['metadata']['dependencies']['total'] ?? null) : null;
        if (! is_int($report['auditReportVersion'] ?? null) || ! is_int($total) || $total < 1) {
            // A report over an empty tree, or something shaped like one, says nothing about the browser tests' packages.
            return "npm audit gave a report that covers no packages ({$how}): it names no audit report version or no packages it checked, so the browser tests' packages were not checked.";
        }
        $found = [];
        foreach ($report['vulnerabilities'] as $package => $vulnerability) {
            foreach (is_array($vulnerability) && is_array($vulnerability['via'] ?? null) ? $vulnerability['via'] : [] as $via) {
                // A name in place of an advisory is a package it is vulnerable through, reported under that package.
                if (! is_array($via)) {
                    continue;
                }
                $link = is_string($via['url'] ?? null) ? $via['url'] : '';
                $found[] = ['package' => (string) $package, 'ids' => array_filter([self::githubId($link)]), 'title' => is_string($via['title'] ?? null) ? $via['title'] : 'an advisory', 'link' => $link];
            }
        }

        return $found;
    }

    /**
     * Run one tool in a folder within the time an audit may take.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  string  $folder  Where it runs.
     * @param  list<string>  $command  The tool and its arguments.
     * @return ProcessResult|string What it did, or why it could not be run.
     */
    private function runAudit(Factory $processes, string $folder, array $command): ProcessResult|string
    {
        try {
            return $processes->newPendingProcess()->path($folder)->timeout(self::TIMEOUT_SECONDS)->run($command);
        } catch (ProcessStartFailedException|ProcessTimedOutException $failure) {
            return "{$command[0]} could not be run: {$failure->getMessage()}";
        }
    }

    /**
     * The GitHub advisory id at the end of an advisory's link, if it is one.
     *
     * @param  string  $link  The link.
     */
    private static function githubId(string $link): ?string
    {
        return preg_match('/(GHSA(?:-[23456789cfghjmpqrvwx]{4}){3})\/?$/', $link, $match) === 1 ? $match[1] : null;
    }
}
