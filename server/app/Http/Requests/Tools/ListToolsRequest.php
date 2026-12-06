<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the tools (docs/design.md ACC-29, ACC-12, D285): only the tools in one area and
 * every area inside it, only those in service or out of it, each if wanted, as {@see ToolListFields} reads
 * them for a tool's place in it too, and the page.
 */
#[Describes('Only the tools in this area and in every area inside it, by its id.', field: 'areaId')]
#[Describes('`true` for only the tools in service, `false` for only those out of service, by their own mark or a mark of their area or an area above it. Left out for both.', field: 'inService')]
#[Filter('areaId', reads: 'area')]
#[Filter('inService')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ListToolsRequest extends ApiRequest
{
    use PagedRequest;
    use ToolListFields;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
