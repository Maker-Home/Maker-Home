<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Support\Imports\ImportRunFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which import runs a list keeps (docs/design.md MIG-3, ADM-1): only one source's runs,
 * one state's or one type's, each if wanted, as the list of runs and a run's place in it both read them.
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
            'type' => ['sometimes', Rule::enum(ImportRunType::class)],
        ];
    }

    /**
     * The runs asked for.
     */
    public function filter(): ImportRunFilter
    {
        $pluginId = $this->validated('pluginId');
        $state = $this->validated('state');
        $type = $this->validated('type');

        return new ImportRunFilter(
            is_string($pluginId) ? $pluginId : null,
            is_string($state) ? ImportRunState::from($state) : null,
            is_string($type) ? ImportRunType::from($type) : null,
        );
    }
}
