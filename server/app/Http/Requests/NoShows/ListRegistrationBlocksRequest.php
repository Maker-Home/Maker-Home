<?php

declare(strict_types=1);

namespace App\Http\Requests\NoShows;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing blocks from registering (docs/design.md EVT-21): only those in some statuses, only
 * one person's, each if wanted, as {@see RegistrationBlockListFields} reads them, and the page.
 */
#[Describes('Only blocks that stand in one of these ways now, by their values with a comma between, as `pending,active`. Left out for every block.', field: 'status')]
#[Describes('Only the blocks of this person.', field: 'personId')]
#[Filter('status')]
#[Filter('personId', reads: 'person')]
final class ListRegistrationBlocksRequest extends ApiRequest
{
    use PagedRequest;
    use RegistrationBlockListFields;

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
