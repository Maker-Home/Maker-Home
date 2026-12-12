<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of an item's place in the list of the Store (docs/design.md ADM-1, SVC-1, EVT-45): the list's own
 * filters, each optional, as {@see ItemListFields} reads them for the list, and no page.
 */
#[Describes('`true` for only the donations, `false` for only the items that are no donation. Left out for both.', field: 'donation')]
#[Describes('Only the items this course lists for every class of it, by the course\'s id, in the order it lists them, those the Store does not show among them. A course that lists none, or an id that names no course, gives none. Sent with eventId, it is refused with invalidArgument.', field: 'courseId')]
#[Describes('Only the items this event lists, by the event\'s id, in the order it lists them, those the Store does not show among them: a class\'s are its course\'s. An event that lists none, or an id that names no event, gives none. Sent with courseId, it is refused with invalidArgument.', field: 'eventId', checkedBeyondRules: true)]
#[Filter('donation')]
final class ReadItemNeighborsRequest extends ApiRequest
{
    use ItemListFields;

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
