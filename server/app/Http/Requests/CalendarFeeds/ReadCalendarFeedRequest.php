<?php

declare(strict_types=1);

namespace App\Http\Requests\CalendarFeeds;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;

/**
 * The input of reading the public calendar feed (docs/design.md EVT-14): the one filter, by category.
 */
#[Describes('Only events that name this category; left out for every event. A category that does not exist gives a feed with no event.', field: 'categoryId')]
final class ReadCalendarFeedRequest extends ApiRequest
{
    /**
     * The filter.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
        ];
    }

    /**
     * The category asked for; null for every event.
     */
    public function categoryId(): ?string
    {
        $categoryId = $this->validated('categoryId');

        return is_string($categoryId) ? $categoryId : null;
    }
}
