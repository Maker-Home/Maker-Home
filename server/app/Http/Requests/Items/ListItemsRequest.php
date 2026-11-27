<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Validator;

/**
 * The input of listing the items (docs/design.md D307, POR-20, API-5, SVC-13, EVT-45): whether to keep to
 * donations or to the items that are no donation, if wanted; whether to keep to the items a course or a
 * general event lists, if wanted; and the page.
 */
#[Describes('`true` for only the donations, `false` for only the items that are no donation. Left out for both.', field: 'donation')]
#[Describes('Only the items this course lists for every class of it, by the course\'s id, in the order it lists them, those the Store does not show among them. A course that lists none, or an id that names no course, gives none. Sent with eventId, it is refused with malformed.', field: 'courseId')]
#[Describes('Only the items this event lists, by the event\'s id, in the order it lists them, those the Store does not show among them: a class\'s are its course\'s. An event that lists none, or an id that names no event, gives none. Sent with courseId, it is refused with malformed.', field: 'eventId', checkedBeyondRules: true)]
#[Filter('donation')]
final class ListItemsRequest extends ApiRequest
{
    use PagedRequest;

    /** What a course's or an event's id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'donation' => ['sometimes', new QueryBoolean],
            'courseId' => ['sometimes', 'string', self::ID_PATTERN],
            'eventId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The check the rules cannot state: the list is kept to a course or to an event, not both.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'eventId' => function (Validator $validator): void {
                if ($this->has('courseId') && $this->has('eventId')) {
                    $validator->errors()->add('eventId', 'Keep the list to a course or to an event, not both.');
                }
            },
        ];
    }

    /**
     * Only donations, or only the items that are no donation; null for both.
     */
    public function donation(): ?bool
    {
        $value = $this->validated('donation');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * The course whose listed items are asked for; null for none.
     */
    public function courseId(): ?string
    {
        $id = $this->validated('courseId');

        return is_string($id) ? $id : null;
    }

    /**
     * The event whose listed items are asked for; null for none.
     */
    public function eventId(): ?string
    {
        $id = $this->validated('eventId');

        return is_string($id) ? $id : null;
    }
}
