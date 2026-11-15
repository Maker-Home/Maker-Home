<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Courses\NewCourse;
use Illuminate\Validation\Validator;

/**
 * The input of making a course (docs/design.md EVT-1, EVT-5, AGE-4): its name, and any of its
 * description, its three default prices, its default length and seats, and its lines for the age bands.
 * A default left out or sent as null is no default, which is never zero: zero is free. Numbers are taken
 * only as JSON numbers.
 */
#[Describes('What the course is called.', field: 'name')]
#[Describes('What every class of the course shares, as plain text, shown as text and never as markup. What a class requires first is said here for now.', field: 'description')]
#[Describes('The default price for a member, before tax and any discount. Left out or null, the course gives no default; zero is free.', field: 'memberPrice')]
#[Describes('A count of minor units, nothing or more.', field: 'memberPrice.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the course is refused with currencyRefused.', field: 'memberPrice.currency')]
#[Describes('The default price for a nonmember, before tax and any discount. Left out or null, the course gives no default; zero is free.', field: 'nonmemberPrice')]
#[Describes('A count of minor units, nothing or more.', field: 'nonmemberPrice.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the course is refused with currencyRefused.', field: 'nonmemberPrice.currency')]
#[Describes('The default materials fee. Left out or null, the course gives no default; zero is none charged.', field: 'materialsFee')]
#[Describes('A count of minor units, nothing or more.', field: 'materialsFee.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the course is refused with currencyRefused.', field: 'materialsFee.currency')]
#[Describes('The default length of a meeting, in seconds. Left out or null, the course gives no default.', field: 'lengthSeconds')]
#[Describes('The default number of seats, counting the people who attend and never an instructor. Left out or null, the course gives no default.', field: 'seats')]
#[Describes('The course\'s lines for the age bands, at most one for a band; a band left out takes part alone. A line for an age that starts no band as the bands are set now is refused with ageBandUnknown.', field: 'ageLines', checkedBeyondRules: true)]
#[Describes('The age the band starts at, in whole years: the band\'s name.', field: 'ageLines.*.fromAge')]
#[Describes('What a person of the band may do at a class of the course.', field: 'ageLines.*.line')]
#[InputDefault('description', '')]
#[Example(['name' => 'Safety class one', 'description' => 'How to use the machine safely.', 'memberPrice' => ['amount' => 0, 'currency' => 'USD'], 'lengthSeconds' => 7200, 'seats' => 6, 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]])]
final class CreateCourseRequest extends ApiRequest
{
    /**
     * The fields: the name required, every other optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return CourseFields::rules(true);
    }

    /**
     * The checks the rules cannot state: no band is given two lines.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['ageLines' => CourseFields::after($this)['ageLines']];
    }

    /**
     * The course to make.
     */
    public function course(): NewCourse
    {
        return new NewCourse(
            name: (string) $this->validated('name'),
            description: CourseFields::description((string) $this->validated('description', InputDefault::of(self::class, 'description'))),
            memberPrice: CourseFields::price($this, 'memberPrice'),
            nonmemberPrice: CourseFields::price($this, 'nonmemberPrice'),
            materialsFee: CourseFields::price($this, 'materialsFee'),
            lengthSeconds: CourseFields::number($this, 'lengthSeconds'),
            seats: CourseFields::number($this, 'seats'),
            ageLines: CourseFields::ageLines($this),
        );
    }
}
