<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Enums\Reports\ReportRunState;
use App\Enums\SettingType;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportRuns;
use App\Support\SettingDeclaration;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Tries;
use Psr\Log\LoggerInterface;

/**
 * Works a heavy report's run (docs/design.md REP-8): pushed in the transaction that began the run, so a
 * call rolled back leaves no job, and run in the worker. It asks the definition for the rows and keeps
 * them, then pushes {@see TellReportRun}, which tells the person the run was for, and is tried again on
 * its own until the message is handed over; a key is told nothing and reads the run when it asks.
 *
 * A run's work cannot be split, so the job does not keep the job queue's own bounds: it is given the
 * seconds of the setting {@see SECONDS_SETTING}, held below what lets the default connection hand a job
 * on, and is tried once. A definition that throws, or a run the catalogue no longer holds, leaves the run
 * failed and its person told. A job that fails for good, killed for its time or its memory where no
 * catch sees it, is failed by the reports part's service provider, which tells the person the same way.
 * A run found done already is told again, which the notifier sends once; one found failed or gone is
 * left as it is, so the job worked twice works nothing twice.
 */
#[Tries(1)]
#[FailOnTimeout]
final class RunHeavyReport implements ShouldQueue
{
    use Queueable;

    /** The seconds the worker gives one heavy run. */
    public const string SECONDS_SETTING = 'reportHeavyRunSeconds';

    /** The most seconds the setting may give: with one statement's wait it stays under the default connection's hand-on time. */
    public const int MOST_SECONDS = 110;

    /**
     * @param  string  $runId  The public id of the run.
     * @param  int  $timeout  The seconds the worker gives it, which Laravel reads from this property.
     */
    public function __construct(
        public readonly string $runId,
        public readonly int $timeout,
    ) {}

    /**
     * The setting of its seconds.
     */
    public static function setting(): SettingDeclaration
    {
        return new SettingDeclaration(self::SECONDS_SETTING, SettingType::Integer, 100);
    }

    /**
     * What the setting must be beyond its type: given a value, what is wrong with it, or null.
     *
     * @param  string|int|bool|array<array-key, mixed>  $seconds  The value.
     */
    public static function settingProblem(string|int|bool|array $seconds): ?string
    {
        return is_int($seconds) && $seconds >= 30 && $seconds <= self::MOST_SECONDS ? null : 'From 30 to '.self::MOST_SECONDS.' seconds.';
    }

    /**
     * Work it.
     *
     * @param  ReportRuns  $runs  The kept runs.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Works the run.
     * @param  Dispatcher  $jobs  Pushes the telling.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ReportRuns $runs, ReportDefinitions $definitions, ReportEngine $engine, Dispatcher $jobs, LoggerInterface $log): void
    {
        $run = $runs->find($this->runId);
        if ($run === null || $run->state === ReportRunState::Failed) {
            return;
        }
        if ($run->state === ReportRunState::Done) {
            $jobs->dispatch(new TellReportRun($this->runId));

            return;
        }
        $definition = $definitions->find($run->reportKey);
        if ($definition === null) {
            $runs->fail($run);
            $log->warning('A heavy report\'s run names a report the catalogue no longer holds', ['runId' => $this->runId, 'reportKey' => $run->reportKey]);
            $jobs->dispatch(new TellReportRun($this->runId));

            return;
        }
        try {
            $engine->work($definition, $run);
        } catch (\Throwable $thrown) {
            $runs->fail($run);
            $log->error('A heavy report could not be worked', ['runId' => $this->runId, 'reportKey' => $run->reportKey, 'exception' => $thrown]);
        }
        $jobs->dispatch(new TellReportRun($this->runId));
    }
}
