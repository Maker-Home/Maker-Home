<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a block's place in the list of blocks from registering (docs/design.md ADM-1, EVT-21): the
 * list's own filters, each optional, as {@see RegistrationBlockListFields} reads them for the list, and no
 * page.
 */
#[Describes('Only blocks that stand in one of these ways now, by their values with a comma between, as `pending,active`. Left out for every block.', field: 'status')]
#[Describes('Only the blocks of this person.', field: 'personId')]
#[Filter('status')]
#[Filter('personId', reads: 'person')]
final class ReadRegistrationBlockNeighborsRequest extends ApiRequest
{
    use RegistrationBlockListFields;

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
