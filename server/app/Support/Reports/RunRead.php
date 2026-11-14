<?php

declare(strict_types=1);

namespace App\Support\Reports;

/**
 * A run as one caller read it (docs/design.md REP-8): the run, and its result as that caller may see it
 * where it is done.
 */
final readonly class RunRead
{
    /**
     * @param  KeptReportRun  $run  The run.
     * @param  ?ReportView  $view  Its result as the caller sees it; null while it is not done.
     */
    public function __construct(
        public KeptReportRun $run,
        public ?ReportView $view,
    ) {}
}
