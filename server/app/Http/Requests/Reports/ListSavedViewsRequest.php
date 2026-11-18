<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Services\Reports\ReportKeyPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the caller's saved views (docs/design.md REP-3, ADM-1): the report, optional, and
 * the page.
 */
#[Describes('Only the views of the report of this key. A key of no report answers an empty page.', field: 'reportKey')]
#[Filter('reportKey')]
final class ListSavedViewsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reportKey' => ['sometimes', 'string', 'max:'.ReportKeyPathResolver::KEY_MAX_LENGTH, 'regex:/'.ReportKeyPathResolver::KEY_PATTERN.'/'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The report asked for, by key; null for every report.
     */
    public function reportKey(): ?string
    {
        $key = $this->validated('reportKey');

        return is_string($key) ? $key : null;
    }
}
