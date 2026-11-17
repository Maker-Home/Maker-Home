<?php

declare(strict_types=1);

namespace App\Http\Requests\CalendarFeeds;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading a person's private calendar feed (docs/design.md EVT-14, API-23): the secret of
 * its address, in the query.
 */
#[Describes('The secret of the feed\'s address, which is its credential: the person\'s id alone is none.', field: 'secret')]
final class ReadPersonCalendarFeedRequest extends ApiRequest
{
    /** The most characters a secret has. */
    public const int SECRET_MAX_LENGTH = 200;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.self::SECRET_MAX_LENGTH],
        ];
    }

    /**
     * The secret sent.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
