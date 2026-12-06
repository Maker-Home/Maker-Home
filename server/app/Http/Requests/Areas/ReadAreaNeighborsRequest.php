<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\ShownWith;

/**
 * The input of an area's place in the list of areas (docs/design.md ADM-1, ACC-29): the list's own filters,
 * each optional, as {@see AreaListFields} reads them for the list, and no page.
 */
#[Describes('Only the areas directly inside this one, by its id.', field: 'parentId')]
#[Describes('`true` for only the areas in service, `false` for only those out of service, by their own mark or a mark of an area above them. Left out for both.', field: 'inService')]
#[Describes('`true` for only the areas the caller may manage, where they may move tools, hardware and other areas to. Left out for every area the caller may see.', field: 'manageable')]
#[Filter('parentId', reads: 'parent')]
#[Filter('inService')]
#[Filter('manageable', shownWith: new ShownWith(Permission::AccessAreaView))]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadAreaNeighborsRequest extends ApiRequest
{
    use AreaListFields;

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
