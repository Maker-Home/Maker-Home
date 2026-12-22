<?php

declare(strict_types=1);

namespace App\Console\Front;

use Psr\Clock\ClockInterface;

/**
 * `mh changelog`: write the admin home's What's new file, {@see FILE}, from git (docs/design.md QUE-1):
 * the commits of the last {@see DAYS} days that carry a `Changelog:` trailer or note ({@see ChangelogEntries}).
 * `mh update` writes it too, in production, once the routes and views are built.
 *
 * It is the front's own and not an artisan command because it needs git and a checkout it may write,
 * which only the host has: production's containers carry no git and mount the checkout read only. It
 * writes into the frontend's folder of the checkout, which the frontend's container mounts, so the home
 * reads it there. The file is written whole under a temporary name and renamed into place, so a page
 * never reads half of it. Where git cannot be run, or its log fails, nothing is written.
 */
final readonly class ChangelogCommand
{
    /** The file, from the checkout's root. */
    public const string FILE = Workplace::FRONTEND_FOLDER.'/storage/app/changelog.json';

    /** How many days back the file reaches. */
    public const int DAYS = 30;

    /**
     * @param  Workplace  $workplace  The checkout.
     * @param  ProcessRunner  $processes  How git is run.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  ClockInterface  $clock  The time the file is written at.
     */
    public function __construct(
        private Workplace $workplace,
        private ProcessRunner $processes,
        private Terminal $terminal,
        private ClockInterface $clock,
    ) {}

    /**
     * Run `mh changelog`.
     *
     * @param  list<string>  $arguments  Everything after `mh changelog`, which takes nothing.
     */
    public function run(array $arguments = []): int
    {
        if ($arguments !== []) {
            $this->terminal->error("mh changelog takes nothing after it, not '".implode(' ', $arguments)."'; nothing was written.");

            return ExitCode::Error->value;
        }
        $failure = $this->write();
        if ($failure !== null) {
            $this->terminal->error($failure);

            return ExitCode::Error->value;
        }

        return ExitCode::Success->value;
    }

    /**
     * Write the file from git, and say how many changes it holds.
     *
     * @return ?string Why nothing was written; null where the file was.
     */
    public function write(): ?string
    {
        $log = $this->processes->capture(['git', 'log', '--since='.self::DAYS.'.days', '--format='.ChangelogEntries::FORMAT], $this->workplace->root);
        if ($log->exitCode === 127) {
            return 'git was not found on this host, so the changelog was not written.';
        }
        if ($log->exitCode !== 0) {
            return 'git log failed, so the changelog was not written.';
        }
        $entries = ChangelogEntries::fromLog($log->output);
        $json = json_encode([
            'writtenAt' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'days' => self::DAYS,
            'entries' => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $file = $this->workplace->root.'/'.self::FILE;
        $folder = dirname($file);
        $temporary = $folder.'/.changelog-'.bin2hex(random_bytes(4)).'.json';
        if ($json === false
            || (! is_dir($folder) && ! @mkdir($folder, 0775, true))
            || @file_put_contents($temporary, $json."\n") === false
            || ! @rename($temporary, $file)) {
            @unlink($temporary);

            return 'The changelog could not be written to '.self::FILE.'.';
        }
        $this->terminal->line('Wrote '.count($entries).' '.(count($entries) === 1 ? 'change' : 'changes').' of the last '.self::DAYS.' days to '.self::FILE.'.');

        return null;
    }
}
