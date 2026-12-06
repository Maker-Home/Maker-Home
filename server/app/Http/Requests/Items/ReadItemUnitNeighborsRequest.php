<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of a unit's place in the list of its item's units (docs/design.md ADM-1, SVC-14): the list's own
 * filters, each optional, as {@see ItemUnitListFields} reads them for the list, and no page.
 */
#[Describes(self::STATE_WORDS, field: 'state')]
#[Describes(self::LOCATION_WORDS, field: 'location')]
#[Filter('state')]
#[Filter('location')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadItemUnitNeighborsRequest extends ApiRequest
{
    use ItemUnitListFields;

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
