<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Items\ListedItemFields;
use App\Http\Requests\Sessions\AgreementsAskedFields;
use App\Http\Requests\Sessions\KeepsMaterialsFeeFields;
use App\Http\Requests\Sessions\PricingLevelChangeFields;
use App\Http\Requests\Sessions\PricingLevelFields;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Requests\Sessions\SessionTermsFields;
use App\Services\Programs\ProgramEditableFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Documents\DocumentText;
use App\Support\Programs\EditableFieldItem;
use App\Support\Programs\NewProgram;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SessionAccessInput;
use Illuminate\Validation\Validator;

/**
 * The input of making a program (docs/design.md EVT-1, EVT-5, AGE-4, R570): its name, and any of its
 * description, its categories, who can come, whether its sessions ask for reviews, the documents it carries, whether the agreements of its place are asked, its pricing levels, its length
 * and seats, which every session of it reads, and its roster type. Who can come left out is everyone, with every band alone.
 * A price of a level, the length or the seats left out or sent as null is none, which is never zero: zero is free. Numbers are taken
 * only as JSON numbers.
 */
#[Describes('Whether it is a class or an event, for good: a class has instructors, a pay arrangement, the certifications it grants and requires and reviews, and an event has none of those, each sent for it refused with notAClass.', field: 'type')]
#[Describes(AgreementsAskedFields::WORDS, field: AgreementsAskedFields::FIELD)]
#[Describes(ProgramFields::REGISTRATION_WORDS.' Left out, people register here.', field: 'registration')]
#[Describes('What the program is called.', field: 'name')]
#[Describes('What every session of the program shares. '.DocumentText::DESCRIPTION_MARKDOWN, field: 'description')]
#[Describes(PricingLevelFields::WORDS.' Left out, every session of it has one level with no price set.', field: PricingLevelFields::FIELD)]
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
#[Describes('The length of a new session of it, in seconds, which a session sent with no end takes. Left out or null, it is not set.', field: 'lengthSeconds')]
#[Describes('The seats of every session of it, counting the people who attend and never an instructor. Left out or null, there is no limit.', field: 'seats')]
#[Describes(ListedItemFields::WORDS.' Every session of it answers them as its own. Left out, it lists none.', field: ListedItemFields::FIELD)]
#[Describes(ListedItemFields::ID_WORDS, field: ListedItemFields::FIELD.'.*')]
#[Describes(PricingLevelChangeFields::WORDS.' Left out, it follows the setting.', field: PricingLevelChangeFields::FIELD, checkedBeyondRules: true)]
#[Describes(PricingLevelChangeFields::ALLOWED_WORDS.' Left out, it is true.', field: PricingLevelChangeFields::ALLOWED)]
#[Describes(KeepsMaterialsFeeFields::WORDS.' Left out, it is null.', field: KeepsMaterialsFeeFields::FIELD)]
#[Describes(SessionTermsFields::CANCEL_WORDS.' '.ProgramFields::TERMS_WORDS.' Left out, it is null.', field: SessionTermsFields::CANCEL_HOURS)]
#[Describes(SessionTermsFields::CANCELLATION_FEE_WORDS.' '.ProgramFields::TERMS_WORDS.' Left out, it is null.', field: SessionTermsFields::CANCELLATION_FEE)]
#[Describes(SessionTermsFields::CLOSES_WORDS.' '.ProgramFields::TERMS_WORDS.' Left out, it is null.', field: SessionTermsFields::CLOSES_HOURS)]
#[Describes('The categories every session of the program is listed under, none to eight. A category not on record, or retired, is refused with unknownReference.', field: 'categoryIds')]
#[Describes(ProgramFields::ROSTER_TYPE_WORDS, field: 'rosterType')]
#[InputDefault('rosterType', RosterTypes::STANDARD)]
#[Describes(ProgramFields::ROSTER_SCOPE_WORDS.' Left out, it starts `registered`.', field: 'rosterScope')]
#[Describes(ProgramFields::EDITABLE_WORDS.' Left out, it lists none.', field: 'instructorEditableFields', checkedBeyondRules: true)]
#[Describes(ProgramFields::EDITABLE_FIELD_WORDS, field: 'instructorEditableFields.*.field')]
#[Describes(ProgramFields::EDITABLE_KEY_WORDS, field: 'instructorEditableFields.*.profileFieldKey')]
#[Describes(ProgramFields::REVIEWS_WORDS.' Left out, it is null.', field: 'reviewsAsked')]
#[Describes(ProgramFields::DOCUMENTS_WORDS.' Left out, it carries none.', field: 'documentIds')]
#[Describes(ProgramFields::GRANTED_WORDS, field: 'grantedCertificationIds')]
#[Describes(ProgramFields::REFRESHED_WORDS, field: 'refreshedCertificationIds')]
#[Describes(ProgramFields::REQUIRED_WORDS, field: 'requiredCertificationIds')]
#[Describes(WhoCanComeFields::NEW_WORDS, field: 'whoCanCome')]
#[Describes(WhoCanComeFields::AUDIENCE_WORDS, field: 'whoCanCome.audience')]
#[Describes(WhoCanComeFields::LINES_WORDS, field: 'whoCanCome.ageLines', checkedBeyondRules: true)]
#[Describes(WhoCanComeFields::FROM_AGE_WORDS, field: 'whoCanCome.ageLines.*.fromAge')]
#[Describes(WhoCanComeFields::LINE_WORDS, field: 'whoCanCome.ageLines.*.line')]
#[NamedInput(WhoCanComeFields::FIELD, WhoCanComeFields::SCHEMA)]
#[Describes(SessionAccessFields::WORDS.' Left out, a session\'s registrations open no place, from a quarter of an hour before each session to a quarter of an hour after, and an outside door waits for an instructor.', field: 'access')]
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
#[InputDefault('description', '')]
#[Example(['type' => 'class', 'name' => 'Safety class one', 'description' => 'How to use the machine safely.', 'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD']]], 'lengthSeconds' => 7200, 'seats' => 6, 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]]])]
#[PartOf('pricingLevels.*.id', 'programId')]
#[NotARecord('documentIds', 'The operation\'s own step judges each document in the list\'s order, one not on record, retired or not readable alike at its own place, so a place tells nothing of whether a document exists.')]
final class CreateProgramRequest extends ApiRequest
{
    /**
     * The fields: the name required, every other optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...ProgramFields::rules(true), ...ListedItemFields::rules()];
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
        return [WhoCanComeFields::FIELD.'.ageLines' => WhoCanComeFields::after($this), SessionAccessFields::FIELD.'.tools' => SessionAccessFields::after($this, true), SessionAccessFields::FIELD.'.unlockAreas' => SessionAccessFields::unlockAfter($this, true), ProgramEditableFields::FIELD => ProgramFields::editableAfter($this), PricingLevelChangeFields::FIELD => PricingLevelChangeFields::after($this)];
    }

    /**
     * The program to make.
     */
    public function program(): NewProgram
    {
        return new NewProgram(
            name: (string) $this->validated('name'),
            description: DocumentText::body((string) $this->validated('description', InputDefault::of(self::class, 'description'))),
            pricingLevels: PricingLevelFields::input($this) ?? [PricingLevelInput::blank()],
            lengthSeconds: ProgramFields::number($this, 'lengthSeconds'),
            seats: ProgramFields::number($this, 'seats'),
            ageLines: WhoCanComeFields::ageLines($this) ?? [],
            type: $this->type(),
            audience: WhoCanComeFields::audience($this) ?? ProgramAudience::Everyone,
            categoryIds: ProgramFields::categoryIds($this) ?? [],
            rosterType: (string) $this->validated('rosterType', InputDefault::of(self::class, 'rosterType')),
            rosterScope: ProgramFields::rosterScope($this) ?? RosterScope::Registered,
            pricingLevelChangeHoursBefore: PricingLevelChangeFields::of($this->validated()),
            pricingLevelChangeAllowed: PricingLevelChangeFields::allowed($this->validated()) ?? true,
            keepsMaterialsFee: KeepsMaterialsFeeFields::of($this->validated()),
            terms: SessionTermsFields::of($this->validated()),
            reviewsAsked: is_bool($this->validated('reviewsAsked')) ? (bool) $this->validated('reviewsAsked') : null,
            agreementsAsked: AgreementsAskedFields::of($this->validated()) ?? true,
            registration: ProgramFields::registration($this->validated()) ?? SessionRegistration::Here,
        );
    }

    /**
     * Whether it is a class or an event.
     */
    public function type(): ProgramType
    {
        return ProgramType::from((string) $this->validated('type'));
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
     * The fields its instructors may set for its students, as sent; null where they were not sent.
     *
     * @return ?list<EditableFieldItem>
     */
    public function editableFields(): ?array
    {
        return ProgramFields::editableFields($this);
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
        return ProgramFields::certificationIds($this, 'requiredCertificationIds');
    }

    /**
     * What a class's registrations open, as sent; null where it was not sent.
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
