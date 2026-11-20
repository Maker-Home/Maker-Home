<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\PersonInclude;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\TakesInclude;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * The input of reading one person (docs/design.md API-25, R577, EVT-1): the includes to give beside the
 * record, and a course whose fields the caller may set for the person is asked, each optional.
 */
#[Describes('The includes to give beside the person, by name with a comma between and each once, as `messages,agreements`. Left out, the person alone is answered. An include this caller may not be given is left out of the answer, and the call is not refused for it.', field: 'include', checkedBeyondRules: true)]
#[Describes('A course, by its id: the answer then carries courseFields, the items of the fields that course lists that the caller may set for the person now, by teaching them through it or by each field\'s own set for every person. An id that names no course the caller may read, a retired course, or one through which they may set nothing, answers it with none, and the person\'s read is not refused for it. Left out, courseFields is null.', field: 'course')]
final class ReadPersonRequest extends ApiRequest
{
    use TakesInclude;

    /**
     * The includes.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->includeRules(), 'course' => ['sometimes', 'string', CourseFields::ID_PATTERN]];
    }

    /**
     * The course whose fields are asked, by its public id; null where none was named.
     */
    public function course(): ?string
    {
        $course = $this->validated('course');

        return is_string($course) ? $course : null;
    }

    /**
     * The check the rules cannot state: no include is named twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return $this->includeChecks();
    }

    /**
     * The enum of a person's includes.
     *
     * @return class-string<PersonInclude>
     */
    #[\Override]
    protected static function includeNames(): string
    {
        return PersonInclude::class;
    }
}
