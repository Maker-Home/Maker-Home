<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing import runs (docs/design.md MIG-3): the source and the state to keep to, each
 * optional, as {@see ImportRunListFields} reads them, and the page.
 */
#[Describes('Only runs from this import source.', field: 'pluginId')]
#[Describes('Only runs in this state.', field: 'state')]
#[Describes('Only runs of this type.', field: 'type')]
#[Filter('pluginId')]
#[Filter('state')]
#[Filter('type')]
final class ListImportRunsRequest extends ApiRequest
{
    use ImportRunListFields;
    use PagedRequest;

    /** A public id. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
