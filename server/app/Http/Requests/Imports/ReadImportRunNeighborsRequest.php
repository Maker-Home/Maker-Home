<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a run's place in the list of import runs: the list's own filters, each optional, and no page
 * (ADM-1, MIG-3).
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
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
