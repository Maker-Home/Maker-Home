<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the hardware (docs/design.md D38, INT-14, HW-5): only hardware of one type, only
 * hardware that stands in one of some states, only that of one area and every area inside it, only that
 * located at one tool or area, each if wanted, as {@see HardwareListFields} reads them, and the page.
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
final class ListHardwareRequest extends ApiRequest
{
    use HardwareListFields;
    use PagedRequest;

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
