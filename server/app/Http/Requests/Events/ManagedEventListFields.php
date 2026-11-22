<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventState;
use App\Http\Requests\DayRangeFields;
use App\Services\Lists\DayRanges;
use App\Support\Contract\QueryBoolean;
use App\Support\Events\ManagedFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields that say which events the admins' list of every event keeps (docs/design.md ADM-1, API-5):
 * words to search for in the name and the filters, each optional, as the list and an event's place in it
 * both read them.
 */
trait ManagedEventListFields
{
    use DayRangeFields;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'state' => ['sometimes', Rule::enum(EventState::class)],
            'audience' => ['sometimes', Rule::enum(EventAudience::class)],
            'from' => ['sometimes', 'string', EventFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', EventFields::DAY_FORMAT],
            ...$this->presetRules(),
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'courseId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'firstOfRunId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
        ];
    }

    /**
     * The checks the rules cannot state: the span does not end before it starts, and a preset is not sent
     * beside a day.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            ...$this->presetCheck(),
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
     * The events asked for, a preset's days resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function filter(DayRanges $ranges): ManagedFilter
    {
        [$from, $until] = $this->rangeDays($ranges);
        $text = fn (string $field): ?string => is_string($this->validated($field)) ? (string) $this->validated($field) : null;
        $state = $text('state');
        $audience = $text('audience');
        $needsTeacher = $this->validated('needsTeacher');

        return new ManagedFilter(
            state: $state === null ? null : EventState::from($state),
            audience: $audience === null ? null : EventAudience::from($audience),
            from: $from,
            until: $until,
            categoryId: $text('categoryId'),
            courseId: $text('courseId'),
            areaId: $text('areaId'),
            needsTeacher: match (true) {
                $needsTeacher === true || $needsTeacher === 'true' => true,
                $needsTeacher === false || $needsTeacher === 'false' => false,
                default => null,
            },
            firstOfRunId: $text('firstOfRunId'),
            words: $this->words(),
        );
    }

    /**
     * The words searched for, each to be found in the event's name; none for any name.
     *
     * @return list<string>
     */
    private function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }
}
