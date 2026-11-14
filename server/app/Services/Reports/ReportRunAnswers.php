<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportRunState;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportRunInput;
use App\Support\Reports\ReportView;
use App\Support\Reports\RunRead;

/**
 * What the operations on runs answer (docs/design.md REP-6, REP-7, REP-8, AUD-2), in one place so each
 * operation holds no rule: a run begun, a run read, a run exported. A run is its caller's own, and
 * another caller's is not found; the caller must still be able to run its report; a done run's result is
 * the caller's view of it, and answering that view records its reading, as a sensitive read for a person
 * and as an export for a key, in the operation's transaction.
 */
final readonly class ReportRunAnswers
{
    /**
     * @param  ReportEngine  $engine  Runs and reads.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportExports  $exports  Records and writes exports.
     */
    public function __construct(
        private ReportEngine $engine,
        private ReportDefinitions $definitions,
        private ReportExports $exports,
    ) {}

    /**
     * Begin a run, and answer it with its result where it is done.
     *
     * @param  Caller  $caller  Who runs it.
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportRunInput  $input  What it is run for.
     * @param  string  $sentTo  The caller's address, where a key's pull is recorded as sent.
     * @return RunRead|Refusal As {@see ReportEngine::start()}.
     */
    public function start(Caller $caller, ReportDefinition $definition, ReportRunInput $input, string $sentTo): RunRead|Refusal
    {
        $run = $this->engine->start($caller, $definition, $input);
        if ($run instanceof Refusal) {
            return $run;
        }

        return $this->answer($caller, $definition, $run, $sentTo);
    }

    /**
     * Read a run.
     *
     * @param  Caller  $caller  Who reads.
     * @param  KeptReportRun  $run  The run.
     * @param  string  $sentTo  The caller's address.
     * @return RunRead|Refusal `notFound` for another caller's run, or for one whose report the
     *                         catalogue no longer holds; as {@see ReportEngine::mayRun()}.
     */
    public function read(Caller $caller, KeptReportRun $run, string $sentTo): RunRead|Refusal
    {
        $definition = $this->ownRunsReport($caller, $run);

        return $definition instanceof Refusal ? $definition : $this->answer($caller, $definition, $run, $sentTo);
    }

    /**
     * Export a done run as a file.
     *
     * @param  Caller  $caller  Who exports.
     * @param  KeptReportRun  $run  The run.
     * @param  ExportPath  $path  A plain download, or one of personal data.
     * @param  string  $sentTo  The caller's address.
     * @return StoredFileDownload|Refusal As {@see read()}; `unavailable` for a run not done; as
     *                                    {@see ReportExports::download()}.
     */
    public function export(Caller $caller, KeptReportRun $run, ExportPath $path, string $sentTo): StoredFileDownload|Refusal
    {
        $definition = $this->ownRunsReport($caller, $run);
        if ($definition instanceof Refusal) {
            return $definition;
        }
        if ($run->state !== ReportRunState::Done) {
            return new Refusal(RefusalCode::Unavailable, 'This run is not done yet. Try again once it is.', 'Only a done run is exported; a waiting one is read again until it is done, and a failed one is run again.');
        }

        return $this->exports->download($caller, $definition, $run, $this->engine->view($caller, $definition, $run), $path, $sentTo);
    }

    /**
     * A run's report, where the run is the caller's and the caller may still run it.
     *
     * @param  Caller  $caller  Who asks.
     * @param  KeptReportRun  $run  The run.
     */
    private function ownRunsReport(Caller $caller, KeptReportRun $run): ReportDefinition|Refusal
    {
        $definition = $this->engine->isFor($caller, $run) ? $this->definitions->find($run->reportKey) : null;
        if ($definition === null) {
            return StandardRefusals::notFound();
        }
        $allowed = $this->engine->mayRun($caller, $definition);

        return $allowed === true ? $definition : $allowed;
    }

    /**
     * A run's answer: with the caller's view of its result once done, whose reading is recorded.
     *
     * @param  Caller  $caller  Who is answered.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run.
     * @param  string  $sentTo  The caller's address.
     */
    private function answer(Caller $caller, ReportDefinition $definition, KeptReportRun $run, string $sentTo): RunRead
    {
        if ($run->state !== ReportRunState::Done) {
            return new RunRead($run, null);
        }
        $view = $this->engine->view($caller, $definition, $run);
        $this->record($caller, $definition, $run, $view, $sentTo);

        return new RunRead($run, $view);
    }

    /**
     * Record the reading of a view.
     *
     * @param  Caller  $caller  Who read.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run.
     * @param  ReportView  $view  What they read.
     * @param  string  $sentTo  The caller's address.
     */
    private function record(Caller $caller, ReportDefinition $definition, KeptReportRun $run, ReportView $view, string $sentTo): void
    {
        $this->exports->recordReading($caller, $definition, $run, $view, $sentTo);
    }
}
