<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Courses\CourseChange;
use Illuminate\Validation\Validator;

/**
 * The input of changing a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only the fields sent are
 * changed, and a change that sends none is refused. A default sent as null is taken away, which is never
 * the same as zero. The lines, where sent, replace the course's whole.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. No class already made from the course is changed by this.')]
#[Describes('What the course is called; a course always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('What every class of the course shares, as plain text, shown as text and never as markup. Empty, or spaces alone, takes the description away.', field: 'description')]
#[Describes('The default price for a member, before tax and any discount; null takes the default away. Zero is free.', field: 'memberPrice')]
#[Describes('A count of minor units, nothing or more.', field: 'memberPrice.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the change is refused with currencyRefused.', field: 'memberPrice.currency')]
#[Describes('The default price for a nonmember, before tax and any discount; null takes the default away. Zero is free.', field: 'nonmemberPrice')]
#[Describes('A count of minor units, nothing or more.', field: 'nonmemberPrice.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the change is refused with currencyRefused.', field: 'nonmemberPrice.currency')]
#[Describes('The default materials fee; null takes the default away. Zero is none charged.', field: 'materialsFee')]
#[Describes('A count of minor units, nothing or more.', field: 'materialsFee.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the change is refused with currencyRefused.', field: 'materialsFee.currency')]
#[Describes('The default length of a meeting, in seconds; null takes the default away.', field: 'lengthSeconds')]
#[Describes('The default number of seats, counting the people who attend and never an instructor; null takes the default away.', field: 'seats')]
#[Describes('The course\'s lines for the age bands from now, whole, at most one for a band: a band left out takes part alone. A line for an age that starts no band as the bands are set now is refused with ageBandUnknown.', field: 'ageLines', checkedBeyondRules: true)]
#[Describes('The age the band starts at, in whole years: the band\'s name.', field: 'ageLines.*.fromAge')]
#[Describes('What a person of the band may do at a class of the course.', field: 'ageLines.*.line')]
final class ChangeCourseRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return CourseFields::rules(false);
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, and no band is given two lines.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return CourseFields::after($this);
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
     * The change asked for, an empty description, or one of spaces alone, kept as no description.
     */
    public function change(): CourseChange
    {
        $name = $this->validated('name');
        $description = $this->validated('description');

        return new CourseChange(
            name: is_string($name) ? $name : null,
            description: is_string($description) ? (trim($description) === '' ? '' : CourseFields::description($description)) : null,
            memberPriceSent: $this->has('memberPrice'),
            memberPrice: CourseFields::price($this, 'memberPrice'),
            nonmemberPriceSent: $this->has('nonmemberPrice'),
            nonmemberPrice: CourseFields::price($this, 'nonmemberPrice'),
            materialsFeeSent: $this->has('materialsFee'),
            materialsFee: CourseFields::price($this, 'materialsFee'),
            lengthSecondsSent: $this->has('lengthSeconds'),
            lengthSeconds: CourseFields::number($this, 'lengthSeconds'),
            seatsSent: $this->has('seats'),
            seats: CourseFields::number($this, 'seats'),
            ageLines: $this->has('ageLines') ? CourseFields::ageLines($this) : null,
        );
    }
}
