<?php

declare(strict_types=1);

namespace App\Http\Requests\Hours;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hours\WeeklyHours;
use App\Support\Refusal;

/**
 * The input of setting an area's weekly hours (docs/design.md ACC-16): the periods, sent whole.
 */
#[Describes(HoursFields::WORDS, field: 'hours')]
#[Describes(HoursFields::DAY_WORDS, field: 'hours.*.dayOfWeek')]
#[Describes(HoursFields::OPENS_WORDS, field: 'hours.*.opens')]
#[Describes(HoursFields::CLOSES_WORDS, field: 'hours.*.closes')]
#[Example(['hours' => [['dayOfWeek' => 'monday', 'opens' => '09:00', 'closes' => '21:00'], ['dayOfWeek' => 'saturday', 'opens' => '10:00', 'closes' => '18:00']]])]
final class SetHoursRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return HoursFields::rules(false);
    }

    /**
     * The hours as checked.
     *
     * @return WeeklyHours|Refusal The hours, or a refusal with code `invalidArgument` from {@see WeeklyHours::check()}.
     */
    public function hours(): WeeklyHours|Refusal
    {
        return HoursFields::hours($this) ?? WeeklyHours::none();
    }
}
