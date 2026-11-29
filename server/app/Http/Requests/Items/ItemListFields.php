<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Validator;

/**
 * The fields that say which items the list of the Store keeps (docs/design.md SVC-1, SVC-13, POR-20, EVT-45,
 * ADM-1): only the donations, or only the items that are no donation; only the items a course or a general
 * event lists, not both; each optional, as the list and an item's place in it both read them.
 */
trait ItemListFields
{
    /** What a course's or an event's id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'donation' => ['sometimes', new QueryBoolean],
            'courseId' => ['sometimes', 'string', self::ID_PATTERN],
            'eventId' => ['sometimes', 'string', self::ID_PATTERN],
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
