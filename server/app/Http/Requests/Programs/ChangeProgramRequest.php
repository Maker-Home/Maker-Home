<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Http\Requests\Sessions\AgreementsAskedFields;
use App\Http\Requests\Sessions\KeepsMaterialsFeeFields;
use App\Http\Requests\Sessions\PricingLevelChangeFields;
use App\Http\Requests\Sessions\PricingLevelFields;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Requests\Sessions\SessionTermsFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Documents\DocumentText;
use App\Support\Programs\EditableFieldItem;
use App\Support\Programs\ProgramChange;
use App\Support\Sessions\SessionAccessInput;
use Illuminate\Validation\Validator;

/**
 * The input of changing a program (EVT-1, EVT-5, AGE-4, PRM-13): only the fields sent
 * are changed, and a change that sends none is refused. The pricing levels, where sent, are given whole. The length or the seats sent as
 * null is taken away, which is never the same as zero. Who can come and the categories, where sent, replace the program's whole.
 */
#[Example(['name' => 'CNC router basics', 'description' => "Learn to set up and run the CNC router safely.\n", 'lengthSeconds' => 10800, 'seats' => 8, 'categoryIds' => ['Fy7nG3wR'], 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 50])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. Its name, description, categories, who can come, whether the agreements of its place are asked, the pricing levels, the length and the seats hold for every session of it from now, those on the calendar included. A person already registered keeps their seat and what they paid, and a purchase already open pays the price it opened with.')]
#[Describes('What the program is called; a program always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('What every session of the program shares. '.DocumentText::DESCRIPTION_MARKDOWN.' Empty, or spaces alone, takes the description away.', field: 'description')]
#[Describes(PricingLevelFields::WORDS.' Taken away from a level while a published session of the program, not over, takes registrations here, a member\'s price, or a nonmember\'s on a program for everyone, is refused with sessionIncomplete. Left out, they are unchanged.', field: PricingLevelFields::FIELD)]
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
#[Describes('The length of a new session of it, in seconds, which a session sent with no end takes; null takes it away. A session already scheduled keeps its end.', field: 'lengthSeconds')]
#[Describes('The seats of every session of it, counting the people who attend and never an instructor; null for no limit. Lowered below what a session has taken, that session is full and nobody loses a seat.', field: 'seats')]
#[Describes('The categories every session of the program is listed under from now, whole, none to eight. A category not on record, or retired, is refused with unknownReference.', field: 'categoryIds')]
#[Describes(ListedItemFields::WORDS.' Every session of it answers them as its own. Left out, it is unchanged.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' A registration already made follows it from now.', field: PricingLevelChangeFields::FIELD, checkedBeyondRules: true)]
#[Describes(PricingLevelChangeFields::ALLOWED_WORDS.' A registration already made follows it from now. Left out, it is unchanged.', field: PricingLevelChangeFields::ALLOWED)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' A registration already made follows it from now.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(SessionTermsFields::CANCEL_WORDS.' '.ProgramFields::TERMS_WORDS, field: SessionTermsFields::CANCEL_SECONDS)]
#[Describes(SessionTermsFields::CANCELLATION_FEE_WORDS.' '.ProgramFields::TERMS_WORDS, field: SessionTermsFields::CANCELLATION_FEE)]
#[Describes(SessionTermsFields::CLOSES_WORDS.' '.ProgramFields::TERMS_WORDS, field: SessionTermsFields::CLOSES_SECONDS)]
#[Describes(AgreementsAskedFields::WORDS, field: AgreementsAskedFields::FIELD)]
#[Describes(ProgramFields::REGISTRATION_WORDS, field: 'registration')]
#[Describes(ProgramFields::REVIEWS_WORDS.' A session whose attendance was handed in already asks nothing more. Left out, it is unchanged.', field: 'reviewsAsked')]
#[Describes(ProgramFields::ROSTER_TYPE_WORDS, field: 'rosterType')]
#[Describes(ProgramFields::ROSTER_SCOPE_WORDS, field: 'rosterScope')]
#[Describes(ProgramFields::EDITABLE_WORDS.' Left out, it is unchanged.', field: 'instructorEditableFields', checkedBeyondRules: true)]
#[Describes(ProgramFields::EDITABLE_FIELD_WORDS, field: 'instructorEditableFields.*.field')]
#[Describes(ProgramFields::EDITABLE_KEY_WORDS, field: 'instructorEditableFields.*.profileFieldKey')]
#[Describes(ProgramFields::DOCUMENTS_WORDS.' Left out, it is unchanged.', field: 'documentIds')]
#[Describes(ProgramFields::GRANTED_WORDS.' Left out, it is unchanged.', field: 'grantedCertificationIds')]
#[Describes(ProgramFields::REFRESHED_WORDS.' Left out, it is unchanged.', field: 'refreshedCertificationIds')]
#[Describes(ProgramFields::REQUIRED_WORDS.' Left out, it is unchanged.', field: 'requiredCertificationIds')]
#[Describes(WhoCanComeFields::WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes(SessionAccessFields::WORDS.' Left out, it is unchanged.', field: 'access')]
#[Describes(SessionAccessFields::AREAS_WORDS, field: 'access.areaIds')]
#[Describes(SessionAccessFields::AREA_ID_WORDS, field: 'access.areaIds.*')]
#[Describes(SessionAccessFields::TOOLS_WORDS, field: 'access.tools', checkedBeyondRules: true)]
#[Describes(SessionAccessFields::TOOL_ID_WORDS, field: 'access.tools.*.toolId')]
#[Describes(SessionAccessFields::INSTRUCTOR_FIRST_WORDS, field: 'access.tools.*.instructorFirst')]
#[Describes(SessionAccessFields::TOOL_UNLOCK_SECONDS_WORDS, field: 'access.tools.*.unlockSeconds')]
#[Describes(SessionAccessFields::STARTS_BEFORE_WORDS, field: 'access.startsBeforeSeconds')]
#[Describes(SessionAccessFields::ENDS_AFTER_WORDS, field: 'access.endsAfterSeconds')]
#[Describes(SessionAccessFields::OUTSIDE_DOORS_WORDS, field: 'access.instructorFirstAtOutsideDoors')]
#[Describes(SessionAccessFields::UNLOCK_AREAS_WORDS, field: 'access.unlockAreas', checkedBeyondRules: true)]
#[Describes(SessionAccessFields::UNLOCK_AREA_ID_WORDS, field: 'access.unlockAreas.*.areaId')]
#[Describes(SessionAccessFields::UNLOCK_SECONDS_WORDS, field: 'access.unlockAreas.*.unlockSeconds')]
#[NamedInput(SessionAccessFields::FIELD, SessionAccessFields::SCHEMA)]
#[PartOf('pricingLevels.*.id', 'programId')]
#[NotARecord('documentIds', 'The operation\'s own step judges each document in the list\'s order, one not on record, retired or not readable alike at its own place, so a place tells nothing of whether a document exists.')]
final class ChangeProgramRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...ProgramFields::rules(false), ...ListedItemFields::rules()];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, no band is given two lines, no tool is
     * named twice, and each door kept unlocked is one of the areas, named once.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ProgramFields::after($this);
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
    public function change(): ProgramChange
    {
        $name = $this->validated('name');
        $description = $this->validated('description');

        return new ProgramChange(
            name: is_string($name) ? $name : null,
            description: is_string($description) ? (trim($description) === '' ? '' : DocumentText::body($description)) : null,
            pricingLevels: PricingLevelFields::input($this),
            lengthSecondsSent: $this->has('lengthSeconds'),
            lengthSeconds: ProgramFields::number($this, 'lengthSeconds'),
            seatsSent: $this->has('seats'),
            seats: ProgramFields::number($this, 'seats'),
            ageLines: WhoCanComeFields::ageLines($this),
            audience: WhoCanComeFields::audience($this),
            categoryIds: ProgramFields::categoryIds($this),
            rosterType: is_string($this->validated('rosterType')) ? (string) $this->validated('rosterType') : null,
            rosterScope: ProgramFields::rosterScope($this),
            pricingLevelChangeSecondsBeforeSent: PricingLevelChangeFields::sent($this->validated()),
            pricingLevelChangeSecondsBefore: PricingLevelChangeFields::of($this->validated()),
            pricingLevelChangeAllowed: PricingLevelChangeFields::allowed($this->validated()),
            keepsMaterialsFeeSent: KeepsMaterialsFeeFields::sent($this->validated()),
            keepsMaterialsFee: KeepsMaterialsFeeFields::of($this->validated()),
            terms: SessionTermsFields::of($this->validated()),
            reviewsAskedSent: array_key_exists('reviewsAsked', $this->validated()),
            reviewsAsked: is_bool($this->validated('reviewsAsked')) ? (bool) $this->validated('reviewsAsked') : null,
            agreementsAsked: AgreementsAskedFields::of($this->validated()),
            registration: ProgramFields::registration($this->validated()),
        );
    }

    /**
     * The certifications it grants, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function grantedCertificationIds(): ?array
    {
        return ProgramFields::certificationIds($this, 'grantedCertificationIds');
    }

    /**
     * The certifications it refreshes, as sent; null where they were not sent.
     *
     * @return ?list<string>
     */
    public function refreshedCertificationIds(): ?array
    {
        return ProgramFields::certificationIds($this, 'refreshedCertificationIds');
    }

    /**
     * The fields its instructors may set for its students, whole, as sent; null where they were not sent.
     *
     * @return ?list<EditableFieldItem>
     */
    public function editableFields(): ?array
    {
        return ProgramFields::editableFields($this);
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
        return ProgramFields::certificationIds($this, 'requiredCertificationIds');
    }

    /**
     * The default of what a session's registrations open, as sent; null where not sent.
     */
    public function access(): ?SessionAccessInput
    {
        return SessionAccessFields::input($this, true);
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
