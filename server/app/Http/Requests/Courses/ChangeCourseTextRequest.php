<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Courses\CourseChange;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;

/**
 * The input of changing the text of a course (docs/design.md EVT-1, EVT-11, POR-12): its description,
 * checked as a change of the course checks it, and nothing else of the course.
 */
#[Describes('What every class of the course shares, whole, in place of what it said. '.DocumentText::DESCRIPTION_MARKDOWN.' What to bring and wear and the materials are written here. Empty, or spaces alone, takes the description away.', field: 'description')]
#[Example(['description' => "Learn to sew a tote bag from start to finish.\nWear closed-toe shoes. Every material is provided."])]
final class ChangeCourseTextRequest extends ApiRequest
{
    /**
     * The one field, which is sent, empty or not.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'description' => ['present', 'string', 'max:'.CourseFields::DESCRIPTION_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The description is the caller's own words, so an empty one is a value: it takes the description away.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['description'];
    }

    /**
     * The change asked for: the description alone, an empty one, or one of spaces alone, kept as none.
     */
    public function change(): CourseChange
    {
        $description = (string) $this->validated('description');

        return new CourseChange(
            name: null,
            description: trim($description) === '' ? '' : DocumentText::body($description),
            pricingLevels: null,
            lengthSecondsSent: false,
            lengthSeconds: null,
            seatsSent: false,
            seats: null,
            ageLines: null,
        );
    }
}
