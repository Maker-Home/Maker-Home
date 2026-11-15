<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Events\ManagedFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of listing every event (docs/design.md ADM-1, API-5): the filters, each optional, and the page.
 */
#[Describes('Only events in this state.', field: 'state')]
#[Describes('Only events for this audience.', field: 'audience')]
#[Describes('Only events with a meeting that starts on this day or later, where the organization is.', field: 'from')]
#[Describes('Only events with a meeting that starts on this day or earlier, where the organization is; not before from.', field: 'until', checkedBeyondRules: true)]
#[Describes('Only events that name this category.', field: 'categoryId')]
#[Describes('Only classes of this course.', field: 'courseId')]
#[Describes('Only events in this room.', field: 'roomId')]
final class ListManagedEventsRequest extends ApiRequest
{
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
            'state' => ['sometimes', Rule::enum(EventState::class)],
            'audience' => ['sometimes', Rule::enum(EventAudience::class)],
            'from' => ['sometimes', 'string', EventFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', EventFields::DAY_FORMAT],
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'courseId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'roomId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the span does not end before it starts.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'until' => function (Validator $validator): void {
                $from = $this->input('from');
                $until = $this->input('until');
                if ($validator->errors()->isEmpty() && is_string($from) && is_string($until) && $until < $from) {
                    $validator->errors()->add('until', 'The span ends on or after the day it starts.');
                }
            },
        ];
    }

    /**
     * The events asked for.
     */
    public function filter(): ManagedFilter
    {
        $text = fn (string $field): ?string => is_string($this->validated($field)) ? (string) $this->validated($field) : null;
        $state = $text('state');
        $audience = $text('audience');

        return new ManagedFilter(
            state: $state === null ? null : EventState::from($state),
            audience: $audience === null ? null : EventAudience::from($audience),
            from: $text('from'),
            until: $text('until'),
            categoryId: $text('categoryId'),
            courseId: $text('courseId'),
            roomId: $text('roomId'),
        );
    }
}
