<?php

declare(strict_types=1);

namespace App\Http\Requests\CalendarFeeds;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;

/**
 * The input of reading the public calendar feed (docs/design.md EVT-14): the one filter, by category.
 */
#[Describes('Only sessions that name this category; left out for every session. A category that does not exist gives a feed with no session.', field: 'categoryId')]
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
            'categoryId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
        ];
    }

    /**
     * The category asked for; null for every session.
     */
    public function categoryId(): ?string
    {
        $categoryId = $this->validated('categoryId');

        return is_string($categoryId) ? $categoryId : null;
    }
}
