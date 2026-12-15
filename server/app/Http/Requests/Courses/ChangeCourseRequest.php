<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Requests\Events\EventTermsFields;
use App\Http\Requests\Events\KeepsMaterialsFeeFields;
use App\Http\Requests\Events\PricingLevelChangeFields;
use App\Http\Requests\Events\PricingLevelFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Courses\CourseChange;
use App\Support\Courses\EditableFieldItem;
use App\Support\Documents\DocumentText;
use App\Support\Events\EventAccessInput;
use Illuminate\Validation\Validator;

/**
 * The input of changing a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13, R570): only the fields sent
 * are changed, and a change that sends none is refused. The pricing levels, where sent, are given whole. The length or the seats sent as
 * null is taken away, which is never the same as zero. Who can come and the categories, where sent, replace the course's whole.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. Its name, description, categories, who can come, whether the agreements of its place are asked, the pricing levels, the length and the seats hold for every class of it from now, those on the calendar included. A person already registered keeps their seat and what they paid, and a purchase already open pays the price it opened with.')]
#[Describes('What the course is called; a course always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('What every class of the course shares. '.DocumentText::DESCRIPTION_MARKDOWN.' Empty, or spaces alone, takes the description away.', field: 'description')]
#[Describes(PricingLevelFields::WORDS.' Taken away from a level while a published class of the course, not over, takes registrations here, a member\'s price, or a nonmember\'s on a course for everyone, is refused with eventIncomplete. Left out, they are unchanged.', field: PricingLevelFields::FIELD)]
#[Describes(PricingLevelFields::ID_WORDS, field: PricingLevelFields::FIELD.'.*.id')]
#[Describes(PricingLevelFields::NAME_WORDS, field: PricingLevelFields::FIELD.'.*.name')]
#[Describes(PricingLevelFields::DESCRIPTION_WORDS, field: PricingLevelFields::FIELD.'.*.description')]
#[Describes(PricingLevelFields::MEMBER_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.memberPrice.currency')]
#[Describes(PricingLevelFields::NONMEMBER_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.nonmemberPrice.currency')]
#[Describes(PricingLevelFields::MATERIALS_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee')]
#[Describes(PricingLevelFields::AMOUNT_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee.amount')]
#[Describes(PricingLevelFields::CURRENCY_WORDS, field: PricingLevelFields::FIELD.'.*.materialsFee.currency')]
#[Describes(PricingLevelFields::LIMIT_WORDS, field: PricingLevelFields::FIELD.'.*.limit')]
#[NamedInput(PricingLevelFields::FIELD.'.*', PricingLevelFields::SCHEMA)]
#[Describes('The length of a meeting of every class of it, in seconds, which a meeting sent with no end takes; null takes it away. A meeting already scheduled keeps its end.', field: 'lengthSeconds')]
#[Describes('The seats of every class of it, counting the people who attend and never an instructor; null for no limit. Lowered below what a class has taken, that class is full and nobody loses a seat.', field: 'seats')]
#[Describes('The categories every class of the course is listed under from now, whole, none to eight. A category not on record, or retired, is refused with unknownReference.', field: 'categoryIds')]
#[Describes(ListedItemFields::WORDS.' Every class of it answers them as its own. Left out, it is unchanged.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' A registration already made follows it from now.', field: PricingLevelChangeFields::FIELD, checkedBeyondRules: true)]
#[Describes(PricingLevelChangeFields::ALLOWED_WORDS.' A registration already made follows it from now. Left out, it is unchanged.', field: PricingLevelChangeFields::ALLOWED)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' A registration already made follows it from now.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(EventTermsFields::CANCEL_WORDS.' '.CourseFields::TERMS_WORDS, field: EventTermsFields::CANCEL_HOURS)]
#[Describes(EventTermsFields::CANCELLATION_FEE_WORDS.' '.CourseFields::TERMS_WORDS, field: EventTermsFields::CANCELLATION_FEE)]
#[Describes(EventTermsFields::CLOSES_WORDS.' '.CourseFields::TERMS_WORDS, field: EventTermsFields::CLOSES_HOURS)]
#[Describes(CourseFields::REVIEWS_WORDS.' A class whose attendance was handed in already asks nothing more. Left out, it is unchanged.', field: 'classReviewsAsked')]
#[Describes(CourseFields::ROSTER_TYPE_WORDS, field: 'rosterType')]
#[Describes(CourseFields::ROSTER_SCOPE_WORDS, field: 'rosterScope')]
#[Describes(CourseFields::EDITABLE_WORDS.' Left out, it is unchanged.', field: 'instructorEditableFields', checkedBeyondRules: true)]
#[Describes(CourseFields::EDITABLE_FIELD_WORDS, field: 'instructorEditableFields.*.field')]
#[Describes(CourseFields::EDITABLE_KEY_WORDS, field: 'instructorEditableFields.*.profileFieldKey')]
#[Describes(CourseFields::DOCUMENTS_WORDS.' Left out, it is unchanged.', field: 'documentIds')]
#[Describes(CourseFields::GRANTED_WORDS.' Left out, it is unchanged.', field: 'grantedCertificationIds')]
#[Describes(CourseFields::REFRESHED_WORDS.' Left out, it is unchanged.', field: 'refreshedCertificationIds')]
#[Describes(CourseFields::REQUIRED_WORDS.' Left out, it is unchanged.', field: 'requiredCertificationIds')]
#[Describes(WhoCanComeFields::WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes(EventAccessFields::WORDS.' Left out, it is unchanged.', field: 'access')]
#[Describes(EventAccessFields::AREAS_WORDS, field: 'access.areaIds')]
#[Describes(EventAccessFields::AREA_ID_WORDS, field: 'access.areaIds.*')]
#[Describes(EventAccessFields::TOOLS_WORDS, field: 'access.tools', checkedBeyondRules: true)]
#[Describes(EventAccessFields::TOOL_ID_WORDS, field: 'access.tools.*.toolId')]
#[Describes(EventAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'access.tools.*.instructorFirst')]
#[Describes(EventAccessFields::TOOL_UNLOCK_SECONDS_WORDS, field: 'access.tools.*.unlockSeconds')]
#[Describes(EventAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(EventAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(EventAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[Describes(EventAccessFields::UNLOCK_AREAS_WORDS, field: 'access.unlockAreas', checkedBeyondRules: true)]
#[Describes(EventAccessFields::UNLOCK_AREA_ID_WORDS, field: 'access.unlockAreas.*.areaId')]
#[Describes(EventAccessFields::UNLOCK_SECONDS_WORDS, field: 'access.unlockAreas.*.unlockSeconds')]
#[NamedInput(EventAccessFields::FIELD, EventAccessFields::SCHEMA)]
#[PartOf('pricingLevels.*.id', 'courseId')]
#[NotARecord('documentIds', 'The operation\'s own step judges each document in the list\'s order, one not on record, retired or not readable alike at its own place, so a place tells nothing of whether a document exists.')]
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
        return [...CourseFields::rules(false), ...ListedItemFields::rules()];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, no band is given two lines, no tool is
     * named twice, and each door kept unlocked is one of the areas, named once.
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
            description: is_string($description) ? (trim($description) === '' ? '' : DocumentText::body($description)) : null,
            pricingLevels: PricingLevelFields::input($this),
            lengthSecondsSent: $this->has('lengthSeconds'),
            lengthSeconds: CourseFields::number($this, 'lengthSeconds'),
            seatsSent: $this->has('seats'),
            seats: CourseFields::number($this, 'seats'),
            ageLines: WhoCanComeFields::ageLines($this),
            audience: WhoCanComeFields::audience($this),
            categoryIds: CourseFields::categoryIds($this),
            rosterType: is_string($this->validated('rosterType')) ? (string) $this->validated('rosterType') : null,
            rosterScope: CourseFields::rosterScope($this),
            pricingLevelChangeHoursBeforeSent: PricingLevelChangeFields::sent($this->validated()),
            pricingLevelChangeHoursBefore: PricingLevelChangeFields::of($this->validated()),
            pricingLevelChangeAllowed: PricingLevelChangeFields::allowed($this->validated()),
            keepsMaterialsFeeSent: KeepsMaterialsFeeFields::sent($this->validated()),
            keepsMaterialsFee: KeepsMaterialsFeeFields::of($this->validated()),
            terms: EventTermsFields::of($this->validated()),
            classReviewsAskedSent: array_key_exists('classReviewsAsked', $this->validated()),
            classReviewsAsked: is_bool($this->validated('classReviewsAsked')) ? (bool) $this->validated('classReviewsAsked') : null,
        );
    }

    /**
     * The certifications it grants, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function grantedCertificationIds(): ?array
    {
        return CourseFields::certificationIds($this, 'grantedCertificationIds');
    }

    /**
     * The certifications it refreshes, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function refreshedCertificationIds(): ?array
    {
        return CourseFields::certificationIds($this, 'refreshedCertificationIds');
    }

    /**
     * The fields its instructors may set for its students, whole, as sent; null where they were not sent.
     *
     * @return ?list<EditableFieldItem>
     */
    public function editableFields(): ?array
    {
        return CourseFields::editableFields($this);
    }

    /**
     * The documents it carries, whole, in order, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function documentIds(): ?array
    {
        return AttachedDocumentFields::ids($this);
    }

    /**
     * The certifications it requires before registering, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function requiredCertificationIds(): ?array
    {
        return CourseFields::certificationIds($this, 'requiredCertificationIds');
    }

    /**
     * What a class's registrations open, as sent; null where it was not sent.
     */
    public function access(): ?EventAccessInput
    {
        return EventAccessFields::input($this, true);
    }

    /**
     * The Store items it lists, whole, in order, as sent; null where they were not sent (EVT-45).
     *
     * @return ?list<string>
     */
    public function itemIds(): ?array
    {
        /** @var array<string, mixed> $body */
        $body = $this->validated();

        return ListedItemFields::of($body);
    }
}
