<?php

declare(strict_types=1);

namespace App\Http\Requests\ReportRuns;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Reports\ReadsReportParameters;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NotARecord;
use App\Support\Reports\ReportRunInput;

/**
 * The input of running a report (REP-2, REP-3, REP-9): the day of a report of one day, or the first and last
 * day of a report of a period, whether to set the period just before beside it, a column to group the rows
 * by, the report's own parameters, and the order of a list's report.
 *
 * Each is checked against the report.
 */
#[Example(['from' => '2030-05-01', 'to' => '2030-05-31', 'comparePrevious' => true])]
#[Describes('The day a report of one day is run for, in the organization\'s time zone, not after today; left out, today. A report of a period refuses it.', field: 'on')]
#[Describes('The first day of a report of a period, both days counted. A report of one day refuses it.', field: 'from')]
#[Describes('The last day of a report of a period, not before the first nor after today, and a year and a day after it at most.', field: 'to')]
#[Describes('Whether the totals of the period of the same length just before are set beside the run\'s own; only a report that compares periods takes it.', field: 'comparePrevious')]
#[Describes('The key of one of the report\'s columns that is not added up, to group the rows by: one row for each value, with the sums of the columns added up.', field: 'groupBy')]
#[Describes('The report\'s own parameters, by name, each one it lists and, where it lists choices, one of them.', field: 'parameters')]
#[Describes('The order the rows are given in, one of the orders the report lists; left out, its list\'s own. Only a report of a list takes it, and an order on a field the caller may not see for everyone is refused, as the list refuses it.', field: 'sort')]
#[InputDefault('comparePrevious', false)]
#[NotARecord('parameters', 'A report\'s parameters narrow its rows as its list\'s filters do, so an id of none or of a record out of reach keeps every row out and is never looked for.')]
final class RunReportRequest extends ApiRequest
{
    use ReadsReportParameters;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'on' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'from' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'comparePrevious' => ['sometimes', 'boolean'],
            ...self::parameterRules(),
        ];
    }

    /** What the run is asked for. */
    public function runInput(): ReportRunInput
    {
        $text = function (string $field): ?string {
            $value = $this->validated($field);

            return is_string($value) ? $value : null;
        };
        $compare = $this->validated('comparePrevious');

        return new ReportRunInput(
            $text('on'),
            $text('from'),
            $text('to'),
            is_bool($compare) ? $compare : InputDefault::of(self::class, 'comparePrevious') === true,
            $this->groupBy(),
            $this->parameters() ?? [],
            $this->sort(),
        );
    }
}
