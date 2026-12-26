<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Contract\StringFormat;
use App\Enums\Reports\ReportRunState;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\RunRead;

/**
 * One run of a report (REP-2, REP-8): what it was asked for, how far it has come, and, once done, its result
 * as the caller may see it.
 *
 * A light report's run is done when it is answered; a heavy one's is read again until it is. It is the
 * caller's own: anyone else is answered as for a run that does not exist. It is kept a short time.
 */
#[Example(['id' => 'Bs5kD8tL', 'reportKey' => 'membershipCounts', 'state' => 'done', 'from' => '2030-05-01', 'to' => '2030-05-31', 'comparePrevious' => false, 'groupBy' => null, 'parameters' => ['plan' => 'Pm3xR7cV'], 'sort' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'finishedAt' => '2030-06-01T06:00:04Z'])]
final readonly class ReportRun
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $reportKey  The report.
     * @param  ReportRunState  $state  How far it has come.
     * @param  string  $from  Its first day; for a report of one day, its day.
     * @param  string  $to  Its last day; for a report of one day, its day.
     * @param  bool  $comparePrevious  Whether the period before is set beside it.
     * @param  ?string  $groupBy  The column its rows are grouped by; null for none.
     * @param  array<string, string>  $parameters  The report's own parameters it was run with.
     * @param  ?string  $sort  The order of a list's report it was run in; null for the list's own.
     * @param  \DateTimeInterface  $createdAt  When it was asked for.
     * @param  ?\DateTimeInterface  $finishedAt  When it was done or failed; null while waiting.
     * @param  ?ReportResult  $result  Its result, once done; null otherwise.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public ReportRunState $state,
        #[Format(StringFormat::Date)] public string $from,
        #[Format(StringFormat::Date)] public string $to,
        public bool $comparePrevious,
        public ?string $groupBy,
        public array $parameters,
        public ?string $sort,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $finishedAt,
        public ?ReportResult $result,
    ) {}

    /**
     * The answer for a run.
     *
     * @param  ?ReportResult  $result  Its result as the caller sees it; null while not done.
     */
    public static function of(KeptReportRun $run, ?ReportResult $result): self
    {
        return new self($run->publicId, $run->reportKey, $run->state, $run->from, $run->to, $run->comparePrevious, $run->groupBy, $run->parameters, $run->sort, $run->createdAt, $run->finishedAt, $result);
    }

    /**
     * The answer for a run as one caller read it.
     *
     * @param  RunRead  $read  The run, with its result as the caller sees it.
     */
    public static function ofRead(RunRead $read): self
    {
        return self::of($read->run, $read->view === null ? null : ReportResult::of($read->view));
    }
}
