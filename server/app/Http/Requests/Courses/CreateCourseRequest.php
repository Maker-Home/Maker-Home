<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Courses\RosterScope;
use App\Enums\Events\EventAudience;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Requests\Events\EventTermsFields;
use App\Http\Requests\Events\KeepsMaterialsFeeFields;
use App\Http\Requests\Events\PricingLevelChangeFields;
use App\Http\Requests\Events\PricingLevelFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Services\Courses\CourseEditableFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Courses\EditableFieldItem;
use App\Support\Courses\NewCourse;
use App\Support\Documents\DocumentText;
use App\Support\Events\EventAccessInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\RosterTypes;
use Illuminate\Validation\Validator;

/**
 * The input of making a course (docs/design.md EVT-1, EVT-5, AGE-4, R570): its name, and any of its
 * description, its categories, who can come, whether its classes ask for reviews, the documents it carries, whether the agreements of its place are asked, its pricing levels, its length
 * and seats, which every class of it reads, and its roster type. Who can come left out is everyone, with every band alone.
 * A price of a level, the length or the seats left out or sent as null is none, which is never zero: zero is free. Numbers are taken
 * only as JSON numbers.
 */
#[Describes('What the course is called.', field: 'name')]
#[Describes('What every class of the course shares. '.DocumentText::DESCRIPTION_MARKDOWN, field: 'description')]
#[Describes(PricingLevelFields::WORDS.' Left out, every class of it has one level with no price set.', field: PricingLevelFields::FIELD)]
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
#[Describes('The length of a meeting of every class of it, in seconds, which a meeting sent with no end takes. Left out or null, it is not set.', field: 'lengthSeconds')]
#[Describes('The seats of every class of it, counting the people who attend and never an instructor. Left out or null, there is no limit.', field: 'seats')]
#[Describes(ListedItemFields::WORDS.' Every class of it answers them as its own. Left out, it lists none.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' Left out, it follows the setting.', field: PricingLevelChangeFields::FIELD, checkedBeyondRules: true)]
#[Describes(PricingLevelChangeFields::ALLOWED_WORDS.' Left out, it is true.', field: PricingLevelChangeFields::ALLOWED)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' Left out, it is false.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(EventTermsFields::CANCEL_WORDS.' '.CourseFields::TERMS_WORDS.' Left out, it is null.', field: EventTermsFields::CANCEL_HOURS)]
#[Describes(EventTermsFields::CANCELLATION_FEE_WORDS.' '.CourseFields::TERMS_WORDS.' Left out, it is null.', field: EventTermsFields::CANCELLATION_FEE)]
#[Describes(EventTermsFields::CLOSES_WORDS.' '.CourseFields::TERMS_WORDS.' Left out, it is null.', field: EventTermsFields::CLOSES_HOURS)]
#[Describes('The categories every class of the course is listed under, none to eight. A category not on record, or retired, is refused with unknownReference.', field: 'categoryIds')]
#[Describes(CourseFields::ROSTER_TYPE_WORDS, field: 'rosterType')]
#[InputDefault('rosterType', RosterTypes::STANDARD)]
#[Describes(CourseFields::ROSTER_SCOPE_WORDS.' Left out, it starts `registered`.', field: 'rosterScope')]
#[Describes(CourseFields::EDITABLE_WORDS.' Left out, it lists none.', field: 'instructorEditableFields', checkedBeyondRules: true)]
#[Describes(CourseFields::EDITABLE_FIELD_WORDS, field: 'instructorEditableFields.*.field')]
#[Describes(CourseFields::EDITABLE_KEY_WORDS, field: 'instructorEditableFields.*.profileFieldKey')]
#[Describes(CourseFields::REVIEWS_WORDS, field: 'classReviewsAsked')]
#[InputDefault('classReviewsAsked', true)]
#[Describes(CourseFields::DOCUMENTS_WORDS.' Left out, it carries none.', field: 'documentIds')]
#[Describes(CourseFields::GRANTED_WORDS, field: 'grantedCertificationIds')]
#[Describes(CourseFields::REFRESHED_WORDS, field: 'refreshedCertificationIds')]
#[Describes(CourseFields::REQUIRED_WORDS, field: 'requiredCertificationIds')]
#[Describes(WhoCanComeFields::NEW_WORDS, field: 'whoCanCome')]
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
#[Describes(EventAccessFields::TOOL_UNLOCK_SECONDS_WORDS, field: 'access.tools.*.unlockSeconds')]
#[Describes(EventAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(EventAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(EventAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[Describes(EventAccessFields::UNLOCK_AREAS_WORDS, field: 'access.unlockAreas', checkedBeyondRules: true)]
#[Describes(EventAccessFields::UNLOCK_AREA_ID_WORDS, field: 'access.unlockAreas.*.areaId')]
#[Describes(EventAccessFields::UNLOCK_SECONDS_WORDS, field: 'access.unlockAreas.*.unlockSeconds')]
#[NamedInput(EventAccessFields::FIELD, EventAccessFields::SCHEMA)]
#[InputDefault('description', '')]
#[Example(['name' => 'Safety class one', 'description' => 'How to use the machine safely.', 'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD']]], 'lengthSeconds' => 7200, 'seats' => 6, 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]]])]
#[PartOf('pricingLevels.*.id', 'courseId')]
#[NotARecord('documentIds', 'The operation\'s own step judges each document in the list\'s order, one not on record, retired or not readable alike at its own place, so a place tells nothing of whether a document exists.')]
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
        return [...CourseFields::rules(true), ...ListedItemFields::rules()];
    }

    /**
     * The checks the rules cannot state: no band is given two lines, no tool is named twice, each door kept
     * unlocked is one of the areas, named once, and the list of
     * the fields instructors may edit names each once, with its key exactly where it needs one, and hours are
     * not sent with a change of pricing level not allowed.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [WhoCanComeFields::FIELD.'.ageLines' => WhoCanComeFields::after($this), EventAccessFields::FIELD.'.tools' => EventAccessFields::after($this, true), EventAccessFields::FIELD.'.unlockAreas' => EventAccessFields::unlockAfter($this, true), CourseEditableFields::FIELD => CourseFields::editableAfter($this), PricingLevelChangeFields::FIELD => PricingLevelChangeFields::after($this)];
    }

    /**
     * The course to make.
     */
    public function course(): NewCourse
    {
        return new NewCourse(
            name: (string) $this->validated('name'),
            description: DocumentText::body((string) $this->validated('description', InputDefault::of(self::class, 'description'))),
            pricingLevels: PricingLevelFields::input($this) ?? [PricingLevelInput::blank()],
            lengthSeconds: CourseFields::number($this, 'lengthSeconds'),
            seats: CourseFields::number($this, 'seats'),
            ageLines: WhoCanComeFields::ageLines($this) ?? [],
            audience: WhoCanComeFields::audience($this) ?? EventAudience::Everyone,
            categoryIds: CourseFields::categoryIds($this) ?? [],
            rosterType: (string) $this->validated('rosterType', InputDefault::of(self::class, 'rosterType')),
            rosterScope: CourseFields::rosterScope($this) ?? RosterScope::Registered,
            pricingLevelChangeHoursBefore: PricingLevelChangeFields::of($this->validated()),
            pricingLevelChangeAllowed: PricingLevelChangeFields::allowed($this->validated()) ?? true,
            keepsMaterialsFee: KeepsMaterialsFeeFields::of($this->validated()),
            terms: EventTermsFields::of($this->validated()),
            classReviewsAsked: (bool) $this->validated('classReviewsAsked', InputDefault::of(self::class, 'classReviewsAsked')),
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
     * The fields its instructors may set for its students, as sent; null where they were not sent.
     *
     * @return ?list<EditableFieldItem>
     */
    public function editableFields(): ?array
    {
        return CourseFields::editableFields($this);
    }

    /**
     * The documents it carries, in order, as sent; null where they were not sent.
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
