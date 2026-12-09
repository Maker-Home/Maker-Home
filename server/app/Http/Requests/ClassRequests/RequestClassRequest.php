<?php

declare(strict_types=1);

namespace App\Http\Requests\ClassRequests;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Models\Areas\Area;
use App\Support\Api\InputRecords;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of asking for a class (docs/design.md EVT-17): a course by its id, or a class suggested by a
 * name and a description, never both, with the days and times that suit.
 */
#[Describes('The course asked for. Sent where no suggestion is, and refused beside one.', field: 'courseId', checkedBeyondRules: true)]
#[Describes('A class that does not exist yet, which goes to the admins who run events to consider. Sent where no course is, and refused beside one.', field: 'suggestion', checkedBeyondRules: true)]
#[Describes('The name of the class suggested.', field: 'suggestion.name')]
#[Describes('What the class suggested would teach.', field: 'suggestion.description')]
#[Describes('The area the class suggested belongs to, whose stewards are told of it and answer it. Left out or null for none.', field: 'suggestion.areaId')]
#[Describes('The days of the week that suit, each once. Left out or empty for any.', field: 'weekdays')]
#[Describes('The times of day that suit, each once. Left out or empty for any.', field: 'timesOfDay')]
#[Example(['courseId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'weekdays' => ['tuesday', 'saturday'], 'timesOfDay' => ['evening']])]
final class RequestClassRequest extends ApiRequest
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
            'suggestion' => ['sometimes', 'array', 'min:1'],
            'suggestion.name' => ['required_with:suggestion', 'string', 'min:1', 'max:200'],
            'suggestion.description' => ['required_with:suggestion', 'string', 'min:1', 'max:2000'],
            'suggestion.areaId' => ['sometimes', 'nullable', 'string', CourseFields::ID_PATTERN],
            ...$this->suitRules(),
        ];
    }

    /**
     * The check that exactly one of a course and a suggestion is sent.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'courseId' => function (Validator $validator): void {
                if ($this->has('courseId') && $this->has('suggestion')) {
                    $validator->errors()->add('courseId', 'Ask for a course or suggest a class, not both.');
                }
            },
            'suggestion' => function (Validator $validator): void {
                if (! $this->has('courseId') && ! $this->has('suggestion')) {
                    $validator->errors()->add('suggestion', 'Choose a course, or suggest a class.');
                }
            },
        ];
    }

    /**
     * What is asked for.
     */
    public function ask(): ClassRequestAsk
    {
        $courseId = $this->validated('courseId');
        $name = $this->validated('suggestion.name');
        $description = $this->validated('suggestion.description');
        $areaId = $this->validated('suggestion.areaId');
        $area = is_string($areaId) ? InputRecords::of($this)->one('suggestion.areaId', Area::class) : null;

        return new ClassRequestAsk(
            is_string($courseId) ? $courseId : null,
            is_string($name) ? $name : null,
            is_string($description) ? $description : null,
            $this->sentWeekdays() ?? [],
            $this->sentTimesOfDay() ?? [],
            $area instanceof Area ? $area : null,
            is_string($areaId) && ! $area instanceof Area,
        );
    }
}
