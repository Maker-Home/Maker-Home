<?php

declare(strict_types=1);

namespace App\Http\Requests\ClassRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Support\ClassRequests\ClassRequestChange;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing a class request (docs/design.md EVT-17): the days and times that suit, each
 * replaced whole where sent, and the course a suggestion is put under.
 */
#[Describes('The days of the week that suit, each once, in place of those there. Empty for any.', field: 'weekdays')]
#[Describes('The times of day that suit, each once, in place of those there. Empty for any.', field: 'timesOfDay')]
#[Describes('The course a suggestion is put under, so that it counts as an ask for that course. Sent only by an admin who manages every request, and only for a suggestion.', field: 'courseId')]
#[Example(['weekdays' => ['saturday', 'sunday'], 'timesOfDay' => ['morning', 'afternoon']])]
final class ChangeClassRequestRequest extends ApiRequest
{
    use ClassRequestFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'courseId' => ['sometimes', 'string', CourseFields::ID_PATTERN],
            ...$this->suitRules(),
        ];
    }

    /**
     * What changes.
     */
    public function change(): ClassRequestChange
    {
        $courseId = $this->validated('courseId');

        return new ClassRequestChange($this->sentWeekdays(), $this->sentTimesOfDay(), is_string($courseId) ? $courseId : null);
    }
}
