<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the items (docs/design.md D307, POR-20, API-5, SVC-13, EVT-45): whether to keep to
 * donations or to the items that are no donation, if wanted; whether to keep to the items a course or a
 * general event lists, if wanted, as {@see ItemListFields} reads them; and the page.
 */
#[Describes('`true` for only the donations, `false` for only the items that are no donation. Left out for both.', field: 'donation')]
#[Describes('Only the items this course lists for every class of it, by the course\'s id, in the order it lists them, those the Store does not show among them. A course that lists none, or an id that names no course, gives none. Sent with eventId, it is refused with invalidArgument.', field: 'courseId')]
#[Describes('Only the items this event lists, by the event\'s id, in the order it lists them, those the Store does not show among them: a class\'s are its course\'s. An event that lists none, or an id that names no event, gives none. Sent with courseId, it is refused with invalidArgument.', field: 'eventId', checkedBeyondRules: true)]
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
