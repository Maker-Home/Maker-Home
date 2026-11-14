<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Services\Reports\ReportKeyPathResolver;
use App\Support\Contract\Describes;

/**
 * The input of saving a view (docs/design.md REP-3): the report, a name, and the report's own
 * parameters with the column its rows are grouped by, each checked against the report.
 */
#[Describes('The key of the report it is a view of, one the caller may run.', field: 'reportKey')]
#[Describes('Its name, its own among the caller\'s views of the report.', field: 'name')]
#[Describes('The key of one of the report\'s columns that is not added up, to group its rows by.', field: 'groupBy')]
#[Describes('The report\'s own parameters, by name.', field: 'parameters')]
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
            ...self::parameterRules(),
        ];
    }

    /**
     * The report's key.
     */
    public function reportKey(): string
    {
        return (string) $this->validated('reportKey');
    }

    /**
     * The view's name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
