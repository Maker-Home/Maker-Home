<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a run's place in the list of import runs (docs/design.md ADM-1, MIG-3): the list's own filters,
 * each optional, as {@see ImportRunListFields} reads them for the list, and no page.
 */
#[Describes('Only runs from this import source.', field: 'pluginId')]
#[Describes('Only runs in this state.', field: 'state')]
#[Describes('Only runs of this type.', field: 'type')]
#[Filter('pluginId')]
#[Filter('state')]
#[Filter('type')]
final class ReadImportRunNeighborsRequest extends ApiRequest
{
    use ImportRunListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
