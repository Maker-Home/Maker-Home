<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionRequests;

use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use Illuminate\Validation\Rule;

/**
 * The fields of a session request that its making and its change share (docs/design.md EVT-17): the days
 * and the times that suit, each a list of fixed words, each once.
 */
trait SessionRequestFields
{
    /**
     * The rules of the days and the times.
     *
     * @return array<string, list<mixed>>
     */
    protected function suitRules(): array
    {
        return [
            'weekdays' => ['sometimes', 'list', 'max:7'],
            'weekdays.*' => [Rule::enum(Weekday::class), 'distinct'],
            'timesOfDay' => ['sometimes', 'list', 'max:3'],
            'timesOfDay.*' => [Rule::enum(TimeOfDay::class), 'distinct'],
        ];
    }

    /**
     * The days sent; null where none were sent.
     *
     * @return ?list<Weekday>
     */
    protected function sentWeekdays(): ?array
    {
        $days = $this->validated('weekdays');

        return is_array($days) ? array_values(array_map(static fn (mixed $day): Weekday => Weekday::from((string) $day), $days)) : null;
    }

    /**
     * The times sent; null where none were sent.
     *
     * @return ?list<TimeOfDay>
     */
    protected function sentTimesOfDay(): ?array
    {
        $times = $this->validated('timesOfDay');

        return is_array($times) ? array_values(array_map(static fn (mixed $time): TimeOfDay => TimeOfDay::from((string) $time), $times)) : null;
    }
}
