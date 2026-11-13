<?php

declare(strict_types=1);

namespace App\Console\Commands\Scheduling;

use App\Services\Scheduling\ScheduledJobRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The scheduler's own command for one row of `scheduled_jobs` (docs/design.md OPS-12): the event each
 * tick makes for a row runs it, in a process of its own, so that a one-off row runs in the background.
 * It is not a person's command and is left out of the menu; a person runs a built-in job with
 * `mh cron run-job` and schedules one through the API.
 */
#[Signature('mh:scheduling:run-scheduled-job
    {scheduledJobId : The public id of the row}')]
#[Description('Run one job a person scheduled, as the scheduler does')]
#[Hidden]
final class RunScheduledJobCommand extends Command
{
    /** The command's name, as the schedule's events name it. */
    public const string NAME = 'mh:scheduling:run-scheduled-job';

    /**
     * Run the row.
     *
     * @param  ScheduledJobRunner  $runner  Runs it.
     */
    public function handle(ScheduledJobRunner $runner): int
    {
        return $runner->run($this->argument('scheduledJobId')) ? self::SUCCESS : self::FAILURE;
    }
}
