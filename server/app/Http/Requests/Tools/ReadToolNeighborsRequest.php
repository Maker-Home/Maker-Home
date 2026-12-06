<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of a tool's place in the list of tools (docs/design.md ADM-1, ACC-29): the list's own filters,
 * each optional, as {@see ToolListFields} reads them for the list, and no page.
 */
#[Describes('Only the tools in this area and in every area inside it, by its id.', field: 'areaId')]
#[Describes('`true` for only the tools in service, `false` for only those out of service, by their own mark or a mark of their area or an area above it. Left out for both.', field: 'inService')]
#[Filter('areaId', reads: 'area')]
#[Filter('inService')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadToolNeighborsRequest extends ApiRequest
{
    use ToolListFields;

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
