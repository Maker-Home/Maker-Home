<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Services\Reports\ReportKeyPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NotARecord;

/**
 * The input of saving a view (REP-3): the report, a name, the report's own parameters with the column its
 * rows are grouped by and the order of its list, each checked against the report, and whether it is shared,
 * which it is unless the caller says not.
 */
#[Example(['reportKey' => 'membershipCounts', 'name' => 'Members by plan', 'shared' => true])]
#[Describes('The key of the report it is a view of, one the caller may run.', field: 'reportKey')]
#[Describes('Its name, its own among the caller\'s views of the report.', field: 'name')]
#[Describes('The key of one of the report\'s columns that is not added up, to group its rows by.', field: 'groupBy')]
#[Describes('The report\'s own parameters, by name.', field: 'parameters')]
#[Describes('The order of the report\'s list, one of the orders the report lists; left out, the list\'s own.', field: 'sort')]
#[Describes('Whether everyone who may open the report\'s list sees it, to read and not to change; left out, true.', field: 'shared')]
#[InputDefault('shared', true)]
#[NotARecord('parameters', 'A report\'s parameters narrow its rows as its list\'s filters do, so an id of none or of a record out of reach keeps every row out and is never looked for.')]
final class CreateSavedViewRequest extends ApiRequest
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
            'reportKey' => ['required', 'string', 'max:'.ReportKeyPathResolver::KEY_MAX_LENGTH, 'regex:/'.ReportKeyPathResolver::KEY_PATTERN.'/'],
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'shared' => ['sometimes', 'boolean'],
            ...self::parameterRules(),
        ];
    }

    /** The report's key. */
    public function reportKey(): string
    {
        return (string) $this->validated('reportKey');
    }

    /** The view's name. */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /** Whether it is shared. */
    public function shared(): bool
    {
        $shared = $this->validated('shared');

        return is_bool($shared) ? $shared : InputDefault::of(self::class, 'shared') === true;
    }
}
