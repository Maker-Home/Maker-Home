<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Reports\ReportRunState;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One run of a report as it is kept (docs/design.md REP-8): working state, not a record. It belongs to
 * the one caller it was run for, a person or a key, and holds the rows its definition gave, before
 * anything is taken out for that caller, which is done each time it is read.
 */
final readonly class KeptReportRun
{
    /**
     * @param  int  $id  Its row key.
     * @param  PublicId  $publicId  Its id.
     * @param  string  $reportKey  The report.
     * @param  ?int  $personKey  The row key of the person it was run for; null for a key.
     * @param  ?int  $integrationKeyKey  The row key of the key that ran it; null for a person.
     * @param  ReportRunState  $state  How far it has come.
     * @param  string  $from  Its first day, `Y-m-d`.
     * @param  string  $to  Its last day, `Y-m-d`.
     * @param  CarbonImmutable  $at  The moment its state is read at.
     * @param  bool  $comparePrevious  Whether the period before is set beside it.
     * @param  ?string  $groupBy  The column its rows are grouped by; null for none.
     * @param  array<string, string>  $parameters  The report's own parameters.
     * @param  ?KeptReportResult  $result  What it found, once done.
     * @param  CarbonImmutable  $createdAt  When it was asked for.
     * @param  ?CarbonImmutable  $finishedAt  When it was done or failed.
     * @param  ?string  $sort  The order of a list's report it was run in; null for the list's own.
     */
    public function __construct(
        public int $id,
        public PublicId $publicId,
        public string $reportKey,
        public ?int $personKey,
        public ?int $integrationKeyKey,
        public ReportRunState $state,
        public string $from,
        public string $to,
        public CarbonImmutable $at,
        public bool $comparePrevious,
        public ?string $groupBy,
        public array $parameters,
        public ?KeptReportResult $result,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $finishedAt,
        public ?string $sort = null,
    ) {}

    /**
     * The query it was run for.
     */
    public function query(): ReportQuery
    {
        return new ReportQuery($this->from, $this->to, $this->at->toDateTimeImmutable(), $this->parameters, $this->sort);
    }
}
