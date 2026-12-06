<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of a piece of hardware's place in the list of hardware (docs/design.md ADM-1, HW-5): the list's
 * own filters, each optional, as {@see HardwareListFields} reads them for the list, and no page.
 */
#[Describes('Only hardware of this type.', field: 'type')]
#[Describes('Only hardware that stands in one of these states now, by their values with a comma between, as `online,offline`. Left out for every state. A retired piece is asked by `retired`.', field: 'state')]
#[Describes('Only hardware that belongs to this area or to an area inside it, by its id: the area it is located at, or its tool\'s area.', field: 'areaId')]
#[Describes('Only hardware located at this tool or area, by its id.', field: 'locationId')]
#[Filter('type')]
#[Filter('state')]
#[Filter('areaId', reads: 'area')]
#[Filter('locationId', reads: 'location')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'state')]
final class ReadHardwareNeighborsRequest extends ApiRequest
{
    use HardwareListFields;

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
