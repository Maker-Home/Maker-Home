<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Events\EventAudience;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventAccessFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Courses\NewCourse;
use App\Support\EventGround\EventAccessInput;
use Illuminate\Validation\Validator;

/**
 * The input of making a course (docs/design.md EVT-1, EVT-5, AGE-4, R570): its name, and any of its
 * description, its categories, who can come, whether the waiver is asked, its three default prices and
 * its default length and seats. Who can come left out is everyone, with every band alone.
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
#[InputDefault('waiverAsked', true)]
#[Describes('The categories every class of the course is listed under, none to eight. A category not on record, or retired, is refused with unknownReference.', field: 'categoryIds')]
#[Describes('Whether every class of the course asks the liability waiver.', field: 'waiverAsked')]
#[Describes(WhoCanComeFields::WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes(EventAccessFields::WORDS.' Left out, a class\'s registrations open no place, from a quarter of an hour before each meeting to a quarter of an hour after, and an outside door waits for an instructor.', field: 'access')]
#[Describes(EventAccessFields::AREAS_WORDS, field: 'access.areaIds')]
#[Describes(EventAccessFields::AREA_ID_WORDS, field: 'access.areaIds.*')]
#[Describes(EventAccessFields::TOOLS_WORDS, field: 'access.tools', checkedBeyondRules: true)]
#[Describes(EventAccessFields::TOOL_ID_WORDS, field: 'access.tools.*.toolId')]
#[Describes(EventAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'access.tools.*.instructorFirst')]
#[Describes(EventAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(EventAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(EventAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[NamedInput(EventAccessFields::FIELD, EventAccessFields::SCHEMA)]
#[InputDefault('description', '')]
#[Example(['name' => 'Safety class one', 'description' => 'How to use the machine safely.', 'memberPrice' => ['amount' => 0, 'currency' => 'USD'], 'lengthSeconds' => 7200, 'seats' => 6, 'waiverAsked' => true, 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]]])]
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
     * The checks the rules cannot state: no band is given two lines, and no tool is named twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [WhoCanComeFields::FIELD.'.ageLines' => WhoCanComeFields::after($this), EventAccessFields::FIELD.'.tools' => EventAccessFields::after($this, true)];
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
            ageLines: WhoCanComeFields::ageLines($this) ?? [],
            audience: WhoCanComeFields::audience($this) ?? EventAudience::Everyone,
            waiverAsked: (bool) $this->validated('waiverAsked', InputDefault::of(self::class, 'waiverAsked')),
            categoryIds: CourseFields::categoryIds($this) ?? [],
        );
    }

    /**
     * What a class's registrations open, as sent; null where it was not sent.
     */
    public function access(): ?EventAccessInput
    {
        return EventAccessFields::input($this, true);
    }
}
