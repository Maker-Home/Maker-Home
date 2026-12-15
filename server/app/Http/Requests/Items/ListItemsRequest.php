<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the items (docs/design.md D307, POR-20, API-5, SVC-13, EVT-45): whether to keep to
 * donations or to the items that are no donation, if wanted; whether to keep to the items a program
 * lists, if wanted, as {@see ItemListFields} reads them; and the page.
 */
#[Describes('`true` for only the donations, `false` for only the items that are no donation. Left out for both.', field: 'donation')]
#[Describes('Only the items this program lists for every session of it, by the program\'s id, in the order it lists them, those the Store does not show among them. A program that lists none, or an id that names no program, gives none.', field: 'programId')]
#[Filter('donation')]
final class ListItemsRequest extends ApiRequest
{
    use ItemListFields;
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
