<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\PlainDocumentText;

/**
 * The input of applying to teach a course (docs/design.md EVT-41): the course by its id, and what the
 * person knows of it, as plain text.
 */
#[Describes('The course applied for: in use, needing more instructors, and one the person is not an instructor of.', field: 'courseId')]
#[Describes('What the person knows of the course, in a few words, for the admins who evaluate them.', field: 'note')]
#[Example(['courseId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'note' => 'I have run the laser cutter at my last job for three years.'])]
final class ApplyToTeachRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'courseId' => ['required', 'string', CourseFields::ID_PATTERN],
            'note' => ['required', 'string', 'min:1', 'max:'.EventFields::NOTE_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The course applied for, by its public id.
     */
    public function courseId(): string
    {
        return (string) $this->validated('courseId');
    }

    /**
     * What the person knows of the course.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
