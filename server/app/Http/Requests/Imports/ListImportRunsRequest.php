<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\Imports\ImportRunState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Imports\ImportRunFilter;
use Illuminate\Validation\Rule;

/**
 * The input of listing import runs (docs/design.md MIG-3): the source and the state to keep to, each
 * optional, and the page.
 */
#[Describes('Only runs from this import source.', field: 'providerId')]
#[Describes('Only runs in this state.', field: 'state')]
final class ListImportRunsRequest extends ApiRequest
{
    use PagedRequest;

    /** A public id. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'providerId' => ['sometimes', 'string', self::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(ImportRunState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The runs asked for.
     */
    public function filter(): ImportRunFilter
    {
        $providerId = $this->validated('providerId');
        $state = $this->validated('state');

        return new ImportRunFilter(
            is_string($providerId) ? $providerId : null,
            is_string($state) ? ImportRunState::from($state) : null,
        );
    }
}
