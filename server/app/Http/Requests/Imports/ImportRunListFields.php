<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\Imports\ImportRunState;
use App\Support\Imports\ImportRunFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which import runs a list keeps (docs/design.md MIG-3, ADM-1): only one source's runs or
 * one state's, each if wanted, as the list of runs and a run's place in it both read them.
 */
trait ImportRunListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'pluginId' => ['sometimes', 'string', ListImportRunsRequest::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(ImportRunState::class)],
        ];
    }

    /**
     * The runs asked for.
     */
    public function filter(): ImportRunFilter
    {
        $pluginId = $this->validated('pluginId');
        $state = $this->validated('state');

        return new ImportRunFilter(
            is_string($pluginId) ? $pluginId : null,
            is_string($state) ? ImportRunState::from($state) : null,
        );
    }
}
