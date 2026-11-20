<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Courses\CourseChange;

/**
 * The input of changing the text of a course (docs/design.md EVT-1, EVT-11, POR-12): its description,
 * checked as a change of the course checks it, and nothing else of the course.
 */
#[Describes('What every class of the course shares, as plain text, shown as text and never as markup, whole, in place of what it said: what to bring and wear and the materials are written here. Empty, or spaces alone, takes the description away.', field: 'description')]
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
            'description' => ['present', 'string', 'max:'.CourseFields::DESCRIPTION_MAX, CourseFields::DESCRIPTION_PATTERN],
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
            description: trim($description) === '' ? '' : CourseFields::description($description),
            memberPriceSent: false,
            memberPrice: null,
            nonmemberPriceSent: false,
            nonmemberPrice: null,
            materialsFeeSent: false,
            materialsFee: null,
            lengthSecondsSent: false,
            lengthSeconds: null,
            seatsSent: false,
            seats: null,
            ageLines: null,
        );
    }
}
