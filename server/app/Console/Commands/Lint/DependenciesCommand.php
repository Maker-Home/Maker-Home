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
 * The advisory databases are asked over the network each run. A check that cannot run or whose answer
 * cannot be read fails, and says why: a check that passes when it could not look would say nothing is
 * wrong when nobody knows. So does an advisory Composer set aside itself, by an `audit` block in a
 * `composer.json`, and a package source it could not reach: the one place an advisory is accepted is
 * {@see AcceptedAdvisories}, with its reason. On a machine with no `npm` (the server's container) the
 * browser tests' packages are not checked, and the command says so and fails: it never says they are
 * clean. The developer's own machine and the browser stage have it.
 */
#[Signature('mh:lint:dependencies')]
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

    /**
     * Run each audit and judge what it reports.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  FrontendCheckout  $frontend  The frontend's folder.
     */
    public function handle(Factory $processes, FrontendCheckout $frontend): int
    {
        $this->matched = [];
        $failed = false;
        $folders = ['The server' => $this->laravel->basePath()];
        if ($frontend->isPresent()) {
            $folders['The frontend'] = $frontend->path;
        }
        foreach ($folders as $label => $folder) {
            $failed = ! $this->judge($label, $this->composerAdvisories($processes, $folder)) || $failed;
        }
        $browserTests = $this->laravel->basePath(self::BROWSER_TESTS);
        if (is_file($browserTests.'/package-lock.json')) {
            $failed = ! $this->judge('The browser tests', $this->npmAdvisories($processes, $browserTests)) || $failed;
        }
        foreach (array_diff_key(AcceptedAdvisories::ACCEPTED, $this->matched) as $id => $acceptance) {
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
            if (AcceptedAdvisories::accepts($advisory['package'], $advisory['ids'])) {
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
     * @return list<array{package: string, ids: list<string>, title: string, link: string}>|string The advisories, or why they could not be read.
     */
    private function composerAdvisories(Factory $processes, string $folder): array|string
    {
        $result = $this->runAudit($processes, $folder, ['composer', 'audit', '--locked', '--format=json', '--no-interaction', '--abandoned=ignore']);
        if (is_string($result)) {
            return $result;
        }
        $report = json_decode($result->output(), true);
        if (! is_array($report) || ! isset($report['advisories']) || ! is_array($report['advisories'])) {
            return 'composer audit gave no report (exit code '.($result->exitCode() ?? 'none').'): '.trim($result->errorOutput() ?: $result->output());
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
            $this->warn('The browser tests: npm is not on this machine, so their packages were not checked. Run mh lint where npm is.');

            return 'npm is not on this machine.';
        }
        $result = $this->runAudit($processes, $folder, ['npm', 'audit', '--json', '--package-lock-only']);
        if (is_string($result)) {
            return $result;
        }
        $report = json_decode($result->output(), true);
        if (! is_array($report) || ! isset($report['vulnerabilities']) || ! is_array($report['vulnerabilities'])) {
            $error = is_array($report) && is_array($report['error'] ?? null) && is_string($report['error']['summary'] ?? null) ? $report['error']['summary'] : trim($result->errorOutput() ?: $result->output());

            return 'npm audit gave no report (exit code '.($result->exitCode() ?? 'none').'): '.$error;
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
