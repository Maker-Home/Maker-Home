<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Services\Reports\ReportKeyPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the saved views a caller is given (docs/design.md REP-3, ADM-1): the report and
 * whether only the caller's own, each optional, and the page.
 */
#[Describes('Only the views of the report of this key. A key of no report answers an empty page.', field: 'reportKey')]
#[Filter('reportKey')]
#[Describes('Only the caller\'s own views, with true; with false or left out, the views other people share as well.', field: 'mine')]
final class ListSavedViewsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reportKey' => ['sometimes', 'string', 'max:'.ReportKeyPathResolver::KEY_MAX_LENGTH, 'regex:/'.ReportKeyPathResolver::KEY_PATTERN.'/'],
            'mine' => ['sometimes', new QueryBoolean],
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

    /**
     * Whether only the caller's own views are asked for.
     */
    public function mine(): bool
    {
        return $this->has('mine') && $this->boolean('mine');
    }
}
