<?php

declare(strict_types=1);

namespace App\Console\Commands\Update;

use App\Services\Imports\ImportRuns;
use App\Services\JobQueue\JobQueueItems;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Psr\Clock\ClockInterface;

/**
 * What runs now, for `mh update` to say before it migrates while the scheduler and the workers run on
 * (docs/design.md OPS-5): each job a worker holds, by its type as the job queue's list names it, with the
 * name it waits under in the job queue and how long it has been held, and each import run waiting or
 * running, with its source and how long. It changes nothing, so it names nobody. `mh update` starts it, since the front's own PHP on a
 * host has no database driver, and it is never typed.
 */
#[Signature('mh:update:running')]
#[Description('Show the jobs the workers hold and the import runs in progress')]
#[Hidden]
final class RunningCommand extends Command
{
    /**
     * Print them, a line for each.
     *
     * @param  JobQueueItems  $items  The job queue.
     * @param  ImportRuns  $runs  The import runs.
     * @param  ClockInterface  $clock  The time now.
     */
    public function handle(JobQueueItems $items, ImportRuns $runs, ClockInterface $clock): int
    {
        $now = CarbonImmutable::instance($clock->now());
        $held = $items->held();
        $inProgress = $runs->waitingOrRunning();
        if ($held === [] && $inProgress === []) {
            $this->line('Nothing is running.');

            return self::SUCCESS;
        }
        $this->line($held === [] ? 'No worker holds a job.' : 'Jobs the workers hold:');
        foreach ($held as $job) {
            $this->line('  '.self::words($job['type'])." ({$job['jobQueueName']} in the job queue), held for ".self::howLong($job['takenAt'], $now));
        }
        $this->line($inProgress === [] ? 'No import run is in progress.' : 'Import runs in progress:');
        foreach ($inProgress as $run) {
            $source = $runs->pluginOf($run)?->manifest->name ?? 'An import source not installed';
            $running = $run->startedAt !== null;
            $this->line('  '.$source.($run->dryRun ? ', a dry run,' : '').($running ? ' running' : ' waiting').' for '.self::howLong(CarbonImmutable::instance($run->startedAt ?? $run->createdAt), $now));
        }

        return self::SUCCESS;
    }

    /**
     * A type of job in words, as the job queue's list shows it: `runImport` is "Run import".
     *
     * @param  string  $type  The type, in lower camel case.
     */
    private static function words(string $type): string
    {
        return ucfirst(strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $type)));
    }

    /**
     * How long since a moment, in the largest unit that reads plainly: seconds, minutes or hours.
     *
     * @param  CarbonImmutable  $since  The moment.
     * @param  CarbonImmutable  $now  The time now.
     */
    private static function howLong(CarbonImmutable $since, CarbonImmutable $now): string
    {
        $seconds = max(0, $now->getTimestamp() - $since->getTimestamp());
        [$count, $unit] = match (true) {
            $seconds < 120 => [$seconds, 'second'],
            $seconds < 7200 => [intdiv($seconds, 60), 'minute'],
            default => [intdiv($seconds, 3600), 'hour'],
        };

        return $count.' '.$unit.($count === 1 ? '' : 's');
    }
}
