<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Reports\DownloadableReport;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Reports\ReportRunState;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportRunInput;
use App\Support\Reports\ReportView;
use App\Support\Reports\RunRead;
use Illuminate\Http\Request;

/**
 * What the operations on runs answer (docs/design.md REP-6, REP-7, REP-8, AUD-2), in one place so each
 * operation holds no rule: a run begun, a run read, a run exported. A run is its caller's own, and
 * another caller's is refused exactly as an id of no run is refused the caller (SEC-10), asked first; a
 * run whose report the catalogue no longer holds is not found; the caller must still be able to run its report, and to be given what
 * the run was asked ({@see ReportEngine::mayRead()}); a done run's result is the caller's view of it, and
 * answering that view records its reading, as a sensitive read for a person and as an export for a key,
 * in the operation's transaction. Only a report given as a file is exported ({@see DownloadableReport}). A
 * run cut at the row limit is not exported: a file is added up by whoever opens it, and the rows it lacks
 * would be missed.
 */
final readonly class ReportRunAnswers
{
    /**
     * @param  ReportEngine  $engine  Runs and reads.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportExports  $exports  Records and writes exports.
     * @param  RecordPermissions  $records  Refuses another caller's run as one that does not exist.
     */
    public function __construct(
        private ReportEngine $engine,
        private ReportDefinitions $definitions,
        private ReportExports $exports,
        private RecordPermissions $records,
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
     * @param  Request  $request  The call, which names who reads and from where.
     * @param  KeptReportRun  $run  The run the path names, as `reportRunId`.
     * @return RunRead|Refusal What an id of no run is answered the caller, for another caller's run;
     *                         `notFound` for one whose report the catalogue no longer holds; as
     *                         {@see ReportEngine::mayRead()}.
     */
    public function read(Request $request, KeptReportRun $run): RunRead|Refusal
    {
        $caller = Caller::of($request);
        $definition = $this->ownRunsReport($request, $run);

        return $definition instanceof Refusal ? $definition : $this->answer($caller, $definition, $run, AddressFacts::of($request)->callerAddress());
    }

    /**
     * Export a done run as a file, of a report given as one ({@see DownloadableReport}), the personal
     * data it holds included.
     *
     * @param  Request  $request  The call, which names who exports and from where.
     * @param  KeptReportRun  $run  The run the path names, as `reportRunId`.
     * @return StoredFileDownload|Refusal As {@see read()}; `notFound` for a run of a report not given as
     *                                    a file; `unavailable` for a run not done; `runTruncated` for a
     *                                    run cut at the row limit; as {@see ReportExports::download()}.
     */
    public function export(Request $request, KeptReportRun $run): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        $definition = $this->ownRunsReport($request, $run);
        if ($definition instanceof Refusal) {
            return $definition;
        }
        if (! $definition instanceof DownloadableReport) {
            return new Refusal(RefusalCode::NotFound, 'This report is not given as a file. Read its run instead.', 'Only the voting roll and the accounting export are given as files (REP-3); every other report is read by its run.');
        }
        if ($run->state !== ReportRunState::Done) {
            return new Refusal(RefusalCode::Unavailable, 'This run is not done yet. Try again once it is.', 'Only a done run is exported; a waiting one is read again until it is done, and a failed one is run again.');
        }
        if ($run->result?->truncated === true) {
            return self::truncated();
        }

        return $this->exports->download($caller, $definition, $run, $this->engine->view($caller, $definition, $run), AddressFacts::of($request)->callerAddress());
    }

    /**
     * The refusal to export a run cut at the row limit.
     */
    public static function truncated(): Refusal
    {
        return new Refusal(
            RefusalCode::RunTruncated,
            'This run found more rows than one run keeps, so a file of it would leave some out. Narrow it, to a shorter period or to fewer people, run it again and export that.',
            'A run cut at reportRowLimit is not exported (REP-3): its totals would be over the kept rows alone.',
        );
    }

    /**
     * A run's report, where the run is the caller's and the caller may still read it: the caller asked
     * first, a run that is not theirs refused as an id of no run is ({@see RecordPermissions::asMissing()});
     * then the record, a run whose report the catalogue no longer holds not found.
     *
     * @param  Request  $request  The call, which names who asks.
     * @param  KeptReportRun  $run  The run the path names, as `reportRunId`.
     */
    private function ownRunsReport(Request $request, KeptReportRun $run): ReportDefinition|Refusal
    {
        $caller = Caller::of($request);
        if (! $this->engine->isFor($caller, $run)) {
            return $this->records->asMissing($request, 'reportRunId');
        }
        $definition = $this->definitions->find($run->reportKey);
        if ($definition === null) {
            return StandardRefusals::notFound();
        }
        $allowed = $this->engine->mayRead($caller, $definition, $run);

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
