<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Contracts\Reports\SortedReport;

/**
 * What a report is asked for (docs/design.md REP-2): the days, both counted, in the organization's time
 * zone, the moment the state is read at, and the values of its own parameters. A report for one day has
 * the same first and last day. The moment is the last day's end, or now where the last day is today, so
 * a report for a past day reads what was true then. A list's report is given the order it is run in,
 * one of its list's own ({@see SortedReport}), or none for the list's own order.
 */
final readonly class ReportQuery
{
    /**
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`, not before the first.
     * @param  \DateTimeImmutable  $at  The moment the state is read at.
     * @param  array<string, string>  $parameters  Each parameter given, by name.
     * @param  ?string  $sort  The order, a value of the list's `sort`; null for the list's own.
     */
    public function __construct(
        public string $from,
        public string $to,
        public \DateTimeImmutable $at,
        public array $parameters = [],
        public ?string $sort = null,
    ) {}

    /**
     * A parameter's value; null where it was not given.
     *
     * @param  string  $name  Its name.
     */
    public function parameter(string $name): ?string
    {
        return $this->parameters[$name] ?? null;
    }

    /**
     * The moment as a database compares it: with its microseconds and its offset, so the connection's
     * time zone cannot shift it.
     */
    public function atText(): string
    {
        return $this->at->format('Y-m-d H:i:s.uP');
    }
}
