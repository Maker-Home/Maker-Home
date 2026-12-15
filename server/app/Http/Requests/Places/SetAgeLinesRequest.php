<?php

declare(strict_types=1);

namespace App\Http\Requests\Places;

use App\Enums\Sessions\AgeLine;
use App\Http\Requests\ApiRequest;
use App\Services\Access\PlaceAgeLines;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of setting a tool's or an area's age lines (docs/design.md AGE-4, PRM-13): the line for each
 * age band, sent whole.
 */
#[Describes('The line for each age band, at most one for a band and twenty at most, sent whole: a band left out is given no line and reads alone. A line for an age that starts no band as the bands are set now is refused with ageBandUnknown, and a band given two lines as invalidArgument.', field: 'ageLines')]
#[Describes('The age the band starts at, in whole years: the band\'s name.', field: 'ageLines.*.fromAge')]
#[Describes('What a person of the band may do there.', field: 'ageLines.*.line')]
#[Example(['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]])]
final class SetAgeLinesRequest extends ApiRequest
{
    /** The highest age a band can start at. */
    private const int MOST_FROM_AGE = 150;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'ageLines' => ['present', 'list', 'max:'.PlaceAgeLines::MOST],
            'ageLines.*' => ['array'],
            'ageLines.*.fromAge' => ['required', 'integer:strict', 'min:0', 'max:'.self::MOST_FROM_AGE],
            'ageLines.*.line' => ['required', Rule::enum(AgeLine::class)],
        ];
    }

    /**
     * The lines as validated, in the order sent.
     *
     * @return list<array{fromAge: int, line: AgeLine}>
     */
    public function ageLines(): array
    {
        $lines = [];
        foreach ((array) $this->validated('ageLines') as $line) {
            $line = (array) $line;
            $lines[] = ['fromAge' => (int) $line['fromAge'], 'line' => AgeLine::from((string) $line['line'])];
        }

        return $lines;
    }
}
