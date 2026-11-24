<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\AccessCard;
use App\ApiClient\AgreementSignature;
use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHolding;
use App\ApiClient\Course;
use App\ApiClient\CredentialAccepts;
use App\ApiClient\EditableField;
use App\ApiClient\FileAnswer;
use App\ApiClient\IdentityCheck;
use App\ApiClient\IdentityDocumentType;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonRequirement;
use App\ApiClient\ProfileField;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RequirementType;
use App\Enums\OnboardingMark;
use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\ProfileFieldWords;
use App\Support\Api\ShownRefusal;
use App\Support\Events\EditableFieldWords;
use App\Support\IdentityDocuments;
use App\Support\Kit\NoPermission;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\OnboardingAgreements;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingPermissions;
use App\Support\Portal\OnboardingRequirements;
use App\Support\Portal\OnboardingWords;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/onboarding/{personId}`: one person's onboarding (docs/design.md MEM-22, MEM-13, MEM-18,
 * AGR-5, AGR-6, CERT-15, ACC-18, ACC-30, EVT-1, POR-12), made for a phone held beside them. It reads the person
 * once with the records the steps can name (`readPerson` with their agreements, their ID checks, their access
 * cards, their certifications and their signature requests), what the step Grant is for and what each of
 * those certifications requires of the person and whether they meet it ({@see self::grantedAndRequired()},
 * `listPersonRequirements`), and their private photo, or their own photo where they have none, drawn inline. A
 * caller who may not grant reads both from the tool's own read, so a caller who may not list certifications is
 * drawn every required step.
 *
 * The head ({@see self::HEAD}) shows the photo, the display name, the legal name beside it where the two
 * differ, since the ID check compares it with the ID, and the standing; nothing else of the record is
 * drawn. Under it the steps ({@see self::STEPS}), in order: first one step for each requirement of the
 * certifications Grant is for, as the server answers them, what the areas that mark a certification as
 * required require and then the certification's own, each once, of the certifications still to grant where any
 * is left; then the course's fields; then Grant. A requirement's step is always drawn, done or not as the server
 * says whether the person meets it, whatever the caller may read of the record behind it, and its line says more
 * where the read gives that record. Where the server gives no state of it, for a caller who reaches the person
 * through a course and may not act on it, the step is drawn with no mark, saying "You do not have permission for
 * this.", its acts disabled, and is not counted. Nothing in
 * the steps is particular to one agreement: an agreement's step is titled by the agreement, the ID check's is
 * "ID and legal name", and a credential's by what it accepts. Each step's button opens its form in the modal,
 * naming the parts a save redraws, or presses in place, and is drawn disabled where the person lacks the
 * permission it asks. Where the requirements cannot be read, the server's refusal stands in their place.
 *
 * Opened from a course ({@see OnboardingFrom}: the tool's first page by course, or a class of an
 * Onboarding course, whose course its read names), the page reads the course (`readCourse`) and then the
 * person with it, so the read says which of the course's fields the caller may set for them
 * (`courseFields`). The fields are one step for each field the course lists, in its order, the private
 * photo, the date of birth, the emergency contact or one of the organization's fields: drawn with Confirm
 * and Edit, which set it through the course, where the read names it as one the caller may set; drawn
 * with its value and Edit disabled where the read gives the value and the caller may not set it; and left
 * out otherwise. None of them is required. The page judges none of this itself. Grant grants the
 * certifications the course grants. Opened with no course, the fields are the private photo alone, and Grant
 * grants what entering requires. The private photo's step offers Use this photo where none is on record, the
 * person gave a photo of their own and, opened from a course, the read names the private photo as one the
 * caller may set. Every step's form and press carries where the page was opened from in its address, so a
 * save redraws the same steps.
 *
 * An agreement's step, while it is not signed, has Show code to sign, which makes a code for the person to
 * scan with their own phone for that agreement, and under More, Email the link and Record paper signature
 * for it. The code's panel ({@see self::CODE}) stands between the head and the steps, empty with no code
 * kept ({@see OnboardingSignatureRequests}). While a request of the code is shown on the page, the steps read
 * themselves again every few seconds, with the code's part, so a signature on the person's phone turns the
 * row without a reload; an emailed link alone reads nothing. A credential's step has Assign card, or Assign
 * another where one is held, where it accepts an access card, and Scan badge where it accepts a QR badge and is
 * not met ({@see ScanBadge}), its scanner on the first such step shown and enabled alone, since one scan meets each. Grant opens the confirm,
 * drawn disabled, naming the requirements still needed, until every one is met, and drawn disabled where they
 * could not be read; it never offers to grant past one.
 *
 * Where the course, or the class it was opened from, cannot be read, the server's refusal is drawn in its
 * own words in place of the requirements, the fields' steps and Grant, never the steps of no course; and where
 * the organization's fields a course lists cannot be named because their list is refused, that refusal is
 * drawn in their place. Neither is a step, nor counted.
 *
 * Opened from a class, the page reads that class (`readEvent`) and draws "Back to {class}" above the
 * steps, leading to the class's page at the same meeting; opened from the tool's own first page, it draws
 * no such link. Opened by a scan with no course, for an instructor who teaches more than one course the
 * tool is drawn by ({@see IdentifyByScan}), it draws above the steps "Open for {course}" for each, each
 * the same person's page with that course in its address.
 *
 * A person under 18 signs their own part and a parent or guardian theirs (AGR-8). Where no age is on
 * record (no date of birth and no age saved) and the server refused a code for want of one, the agreement's
 * step first asks "Is {name} 18 or older?", with 18 or older and Under 18, each saving the answer in place
 * ({@see SaveStatedAge}) and then drawing the step as it is for that answer; until then neither the code nor
 * the link is offered. For a person under 18 the line says both parts are needed and which is still to sign,
 * as the steps are read again.
 */
final readonly class ShowOnboardingPerson
{
    /** The page's title where the person cannot be read. */
    public const string TITLE = 'Onboarding';

    /** The part that holds the head: the photo, the names and the standing. */
    public const string HEAD = 'onboardingHead';

    /** The part that holds the steps. */
    public const string STEPS = 'onboardingSteps';

    /** The parts a save that can change the legal name or the photo redraws: the head and the steps. */
    public const string HEAD_AND_STEPS = 'onboardingHead onboardingSteps';

    /** The part that holds the code to sign, between the head and the steps. */
    public const string CODE = 'onboardingCode';

    /** The parts a press of the code redraws: the code's and the steps. */
    public const string CODE_AND_STEPS = 'onboardingCode onboardingSteps';

    /** The seconds between two reads of the steps while a request is open or a code is kept. */
    public const int READ_AGAIN_SECONDS = 5;

    /** The form of each answer to the question of age, as its refusal names it. */
    public const string AGE_FORM = 'onboardingStatedAge';

    /** The name the answer to the last Scan badge is kept under for the page. */
    public const string BADGE_SCANNED = 'onboardingBadgeScan';

    /** The field of the address that names the class the page was opened from. */
    public const string FROM_CLASS = OnboardingFrom::CLASS_;

    /** The field of the address that names the meeting of that class the page leads back to. */
    public const string FROM_MEETING = OnboardingFrom::MEETING;

    /** The form of Use this photo, as its refusal names it. */
    public const string USE_PHOTO_FORM = 'onboardingUsePhoto';

    /** The form of a field's Confirm, as its refusal names it, with the field's token after it. */
    public const string CONFIRM_FORM = 'onboardingConfirm.';

    /** The name a scan keeps the courses under, by id and name, that the person may be opened for. */
    public const string SCAN_COURSES = 'onboardingScanCourses';

    /** The most of the organization's fields read: the largest page the API gives. */
    private const int PROFILE_FIELDS = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $caller  What the person may do.
     * @param  PortalAnswers  $answers  The page when the person cannot be read.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The time zone every time is written in.
     * @param  ClockInterface  $clock  Now, which says whether a time was today.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Factory  $views  Blade.
     * @param  OnboardingSignatureRequests  $signing  The code to sign and the links sent.
     * @param  IdempotencyKeys  $keys  The key Show code to sign carries.
     * @param  AdminFeedback  $feedback  The courses a scan kept for the page, and the answer to the last Scan badge.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $caller,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
        private OnboardingSignatureRequests $signing,
        private IdempotencyKeys $keys,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key each press carries.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $from = OnboardingFrom::query($request);
        $fromClass = $this->fromClass($from);
        $course = $fromClass instanceof ShownRefusal ? $fromClass : $this->course($from[OnboardingFrom::COURSE] ?? $fromClass['courseId'] ?? null);
        $refused = $course instanceof ShownRefusal ? $course : null;
        $course = $course instanceof Course ? $course : null;
        $fromClass = is_array($fromClass) ? $fromClass : null;
        // Read with the course, so the server says which of its fields the caller may set for the person.
        $person = $this->api->readPerson($personId, implode(',', [PersonInclude::Agreements->value, PersonInclude::IdentityChecks->value, PersonInclude::AccessCards->value, PersonInclude::CertificationHoldings->value, PersonInclude::SignatureRequests->value]), $course?->id);
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }
        $at = ['personId' => $person->id, ...$from, ...($course === null ? [] : [OnboardingFrom::COURSE => $course->id])];
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $zone = $this->organization->zone();
        $signing = $this->signing->of($request, $person->id, $person->included?->signatureRequests?->items, $this->caller->holds(PermissionKey::MembersAgreementRecordPaper), $now, $zone);
        $faults = FormFaults::fromSession($request->session());
        // What the step Grant is for, and what each of those certifications requires, are read once for the page.
        [$granted, $requirements] = $refused === null ? $this->grantedAndRequired($person, $course?->id) : [[], []];
        $steps = array_filter([
            ...$this->requirements($request, $person, $requirements, $at, $signing, $now, $zone),
            ...($refused === null ? $this->fields($person, $course, $at, $faults, $now, $zone) : ['field:course' => ['refused' => $refused]]),
            'grant' => $refused === null ? $this->grant($person, $course, $granted, $at, is_array($requirements) ? OnboardingRequirements::unmet($requirements) : null, $now, $zone) : null,
        ], static fn (?array $step): bool => $step !== null);
        $counted = array_filter($steps, static fn (array $step): bool => ! isset($step['refused']) && ($step['mark'] ?? null) !== null);

        return new Response($this->views->make('portal.onboarding.person', [
            'person' => $person,
            'legalName' => is_string($person->legalName) && $person->legalName !== '' && $person->legalName !== $person->displayName ? $person->legalName : null,
            'picture' => $this->picture($person),
            'steps' => $steps,
            'done' => count(array_filter($counted, static fn (array $step): bool => $step['mark'] === OnboardingMark::Done)),
            'of' => count($counted),
            'back' => $this->urls->route('portal.onboarding'),
            'fromClass' => $fromClass,
            'openFor' => $from === [] ? $this->openFor($person->id) : [],
            'signing' => $signing,
        ])->render());
    }

    /**
     * What the step Grant is for, each by id and name, and what those still to grant require of the person, each
     * requirement once ({@see OnboardingRequirements}). A caller who may grant reads what Grant is for
     * ({@see ShowGrant::granted()}) and names those certifications, the ones the person does not hold where any
     * is left. A caller who may not grant, or whose list of what Grant is for or whose named read is refused, as
     * for a certification outside the limit they grant within, and who acts on the person in another step,
     * reads the tool's own read, which names the certifications itself, and is drawn the requirements of those
     * the person does not hold where any is left. Where the tool's read is refused too, the named read's refusal
     * stands in place of the requirements, with Grant disabled, or, with nothing named, the tool's refusal with
     * nothing to grant.
     *
     * @param  Person  $person  The person, read with their certifications.
     * @param  ?string  $courseId  The course the page was opened for; null for none.
     * @return array{0: list<array{id: string, name: string}>|Refusal, 1: list<PersonRequirement>|Refusal}
     */
    private function grantedAndRequired(Person $person, ?string $courseId): array
    {
        $acts = OnboardingPermissions::actsOnThePerson($this->caller);
        $named = null;
        if ($this->caller->holds(PermissionKey::CertificationsCertificationHoldingCreate) || ! $acts) {
            $granted = ShowGrant::granted($this->api, $courseId);
            if (is_array($granted)) {
                $left = ShowGrant::stillToGrant($person, $granted);
                $required = $granted === [] ? [] : OnboardingRequirements::of($this->api, $person->id, array_column($left === [] ? $granted : $left, 'id'));
                if (! $required instanceof Refusal || ! $acts) {
                    return [$granted, $required];
                }
                $named = [$granted, $required];
            } elseif (! $acts) {
                return [$granted, []];
            }
        }
        $tool = OnboardingRequirements::ofTheTool($this->api, $person->id, $courseId);
        if ($tool instanceof Refusal) {
            return $named ?? [[], $tool];
        }

        return [$tool['granted'], OnboardingRequirements::forStillToGrant($tool['requirements'], ShowGrant::stillToGrant($person, $tool['granted']))];
    }

    /**
     * "Open for {course}": for each course a scan kept for the page, the same person's page with that
     * course in its address; empty where none was kept.
     *
     * @param  string  $personId  The person's id.
     * @return list<array{words: string, href: string}>
     */
    private function openFor(string $personId): array
    {
        $links = [];
        foreach ($this->feedback->kept(self::SCAN_COURSES) ?? [] as $courseId => $name) {
            $links[] = ['words' => 'Open for '.$name, 'href' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, OnboardingFrom::COURSE => $courseId])];
        }

        return $links;
    }

    /**
     * "Back to {class}": the class the page was opened from, by its title, its page at the meeting
     * named, and its course; null where the address names no class; the refusal where the class cannot
     * be read.
     *
     * @param  array<string, string>  $from  Where the page was opened from ({@see OnboardingFrom}).
     * @return array{words: string, href: string, courseId: ?string}|ShownRefusal|null
     */
    private function fromClass(array $from): array|ShownRefusal|null
    {
        $eventId = $from[OnboardingFrom::CLASS_] ?? null;
        if ($eventId === null) {
            return null;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->refusals->forPerson($event, 'readEvent');
        }
        $meetingId = $from[OnboardingFrom::MEETING] ?? null;

        return [
            'words' => 'Back to '.$event->title,
            'href' => $meetingId !== null
                ? $this->urls->route('portal.teaching.meeting', ['eventId' => $event->id, 'meetingId' => $meetingId])
                : $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            'courseId' => $event->course?->id,
        ];
    }

    /**
     * The course the page was opened from, through the tool's first page or a class of it, as readCourse
     * answers it; null for none; the refusal where it cannot be read, which is drawn in place of the
     * course's steps.
     *
     * @param  ?string  $courseId  The course's id; null for none.
     */
    private function course(?string $courseId): Course|ShownRefusal|null
    {
        if ($courseId === null) {
            return null;
        }
        $course = $this->api->readCourse($courseId);

        return $course instanceof Refusal ? $this->refusals->forPerson($course, 'readCourse') : $course;
    }

    /**
     * The steps of what the certifications Grant is for require ({@see OnboardingRequirements}), one for each
     * requirement in the order the server answers them, keyed `requirement:` and its place, each done where the
     * server says the person meets it, whether or not the caller may read the record behind it. Where the read
     * is refused, its refusal stands once, keyed `requirement:refused`, in their place.
     *
     * @param  Request  $request  The request, for the key Show code to sign carries and what the last press left.
     * @param  Person  $person  The person, as read.
     * @param  list<PersonRequirement>|Refusal  $requirements  The requirements, or the refusal of their read.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  array{sent: ?string, sentAbout: ?string}  $signing  Where the newest open link went, as a sentence, and its agreement.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, array<string, mixed>>
     */
    private function requirements(Request $request, Person $person, array|Refusal $requirements, array $at, array $signing, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        if ($requirements instanceof Refusal) {
            return ['requirement:refused' => ['refused' => $this->refusals->forPerson($requirements, 'listPersonRequirements')]];
        }
        $faults = FormFaults::fromSession($request->session());
        $ageAsked = $faults->refusalFor(OnboardingSignatureRequests::CODE_FORM)?->code === RefusalCode::AgeNeeded->value || $faults->refusalFor(self::AGE_FORM) !== null;
        $pressed = $request->old(OnboardingSignatureRequests::AGREEMENT);
        $unmet = array_values(array_filter($requirements, static fn (PersonRequirement $requirement): bool => ! $requirement->met && OnboardingRequirements::type($requirement) === RequirementType::Agreement));
        $answersAt = null;
        foreach ($unmet as $requirement) {
            if ($answersAt === null || $requirement->document?->id === $pressed) {
                $answersAt = $requirement->document?->id;
            }
        }
        $steps = [];
        $scanDrawn = false;
        foreach ($requirements as $index => $requirement) {
            $step = match (OnboardingRequirements::type($requirement)) {
                RequirementType::Agreement => $this->agreement($request, $person, $requirement, $at, $signing, $requirement->document?->id === $answersAt ? $faults : null, $ageAsked, $now, $zone),
                RequirementType::IdentityCheck => $this->identity($person, $requirement, $at, $now, $zone),
                RequirementType::Credential => $this->credential($person, $requirement, $at, $now, $zone),
                null => ['type' => 'unknown', 'title' => OnboardingRequirements::name($requirement), 'mark' => $requirement->met ? OnboardingMark::Done : OnboardingMark::ToDo, 'line' => null],
            };
            // One badge scan meets every credential that accepts the badge, so the page draws one scan panel.
            $step = $requirement->met === null ? self::unshown($step) : $step;
            // A disabled Scan badge draws only its button, so the scanner goes to the first step shown and enabled.
            if (($step['scan'] ?? null) !== null && $step['scan']['permitted'] === true) {
                $step['scan'] = $scanDrawn ? null : $step['scan'];
                $scanDrawn = true;
            }
            $steps['requirement:'.$index] = $step;
        }

        return $steps;
    }

    /**
     * A requirement's step whose state the caller is not shown (`met` null: they reach the person through a
     * course and may not act on it): drawn with no mark, saying the caller does not have permission, every
     * act of it disabled.
     *
     * @param  array<string, mixed>  $step  The step as drawn for a state.
     * @return array<string, mixed>
     */
    private static function unshown(array $step): array
    {
        $step['mark'] = null;
        $step['line'] = NoPermission::WORDS;
        $step['permitted'] = false;
        $step['age'] = null;
        $step['refusal'] = null;
        foreach (['card', 'scan'] as $act) {
            if (is_array($step[$act] ?? null)) {
                $step[$act]['permitted'] = false;
                $step[$act]['answer'] = null;
            }
        }
        if (is_array($step['more'] ?? null)) {
            $step['more'] = array_map(static fn (array $act): array => ['permitted' => false] + $act, $step['more']);
        }

        return $step;
    }

    /**
     * The step of an agreement the person must sign, titled by the agreement: done where the server says they
     * are current in it. Its line names the newest signature of it and how it was made, where the read gives
     * their agreements, or says it is not signed yet and, where the newest open link is for it, where that
     * went. While it is not signed, its button is Show code to sign, a press that makes a code for this
     * agreement, and its More holds Email the link and Record paper signature, each opening its form in the
     * modal for this agreement. Where the server refused a code for want of an age, the step the press came
     * from asks it ({@see self::ageQuestion()}): `age` holds the question, and neither the code nor the link is
     * offered until it is answered. For a person under 18 the line adds that both parts are needed, and which
     * is still to sign.
     *
     * @param  Request  $request  The request, for the key Show code to sign carries.
     * @param  Person  $person  The person, as read.
     * @param  PersonRequirement  $requirement  The requirement.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  array{sent: ?string, sentAbout: ?string}  $signing  Where the newest open link went, and its agreement.
     * @param  ?FormFaults  $faults  What the last press left, where this step draws it; null where another does.
     * @param  bool  $ageAsked  Whether the last press asks the person's age first.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, mixed>
     */
    private function agreement(Request $request, Person $person, PersonRequirement $requirement, array $at, array $signing, ?FormFaults $faults, bool $ageAsked, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $documentId = $requirement->document->id ?? '';
        $agreement = null;
        foreach ($person->included->agreements->items ?? [] as $each) {
            if ($each->documentId === $documentId) {
                $agreement = $each;
            }
        }
        $newest = null;
        foreach ($agreement->signatures ?? [] as $signature) {
            if (! $signature->voided && ($newest === null || $signature->signedAt > $newest->signedAt)) {
                $newest = $signature;
            }
        }
        $done = $requirement->met;
        $minor = ! $done && $agreement instanceof PersonAgreement && MinorSignatures::isMinors($agreement);
        $age = $done || $faults === null || ! $ageAsked ? null : $this->ageQuestion($person, $at);
        $line = $done
            ? ($newest instanceof AgreementSignature ? 'Signed '.OnboardingWords::when($newest->signedAt, $now, $zone).', '.OnboardingWords::how($newest->place).'.' : 'Signed.')
            : 'Not signed yet.'
                .($minor ? ' Both '.$person->displayName.' and a parent or guardian sign. '.MinorSignatures::stillToSignLine($agreement, $person->displayName) : '')
                .($signing['sent'] !== null && $signing['sentAbout'] === $documentId ? ' '.$signing['sent'] : '');
        $permitted = $this->caller->holds(PermissionKey::MembersAgreementRecordPaper);
        $named = [...$at, OnboardingAgreements::FIELD => $documentId];
        $paper = ['words' => 'Record paper signature', 'href' => $this->urls->route('portal.onboarding.paperSignatures.create', $named), 'permitted' => $permitted];

        return [
            'type' => RequirementType::Agreement->value,
            'documentId' => $documentId,
            'title' => OnboardingRequirements::name($requirement),
            'mark' => $done ? OnboardingMark::Done : OnboardingMark::ToDo,
            'line' => $line,
            'action' => $done ? null : 'Show code to sign',
            'permitted' => $permitted,
            'age' => $age,
            'refusal' => $done ? null : ($faults?->refusalFor(OnboardingSignatureRequests::CODE_FORM) ?? $faults?->refusalFor(self::AGE_FORM))?->message,
            'code' => $done || $age !== null ? null : [
                'action' => $this->urls->route('portal.onboarding.signatureRequests', $at),
                'key' => $this->keys->forForm($request, OnboardingSignatureRequests::CODE_FORM),
            ],
            'more' => match (true) {
                $done => [],
                $age !== null => [$paper],
                default => [['words' => 'Email the link', 'href' => $this->urls->route('portal.onboarding.signatureRequests.email', $named), 'permitted' => $permitted], $paper],
            },
        ];
    }

    /**
     * The question of age, asked where the server refused a code for want of one (`ageNeeded`), and again
     * where an answer to it was refused: "Is Sample
     * Person 18 or older?", with where each answer is sent and whether the person may save it
     * (members.person.correct, which changePerson asks for the age). It is not asked before that, since
     * the person's read leaves out `under18` for a caller not shown ages exactly as it gives null where
     * nothing is on record.
     *
     * @param  Person  $person  The person, as read.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @return array{question: string, action: string, permitted: bool}
     */
    private function ageQuestion(Person $person, array $at): array
    {
        return [
            'question' => 'Is '.$person->displayName.' 18 or older?',
            'action' => $this->urls->route('portal.onboarding.statedAge', $at),
            'permitted' => $this->caller->holds(PermissionKey::MembersPersonCorrect),
        ];
    }

    /**
     * The step of the ID check, with the legal name: done where the server says a check of a government ID is
     * on record. Where the read gives the person's checks, its line says when and by whom the newest was made,
     * and on which document. Its button checks the ID, with the legal name.
     *
     * @param  Person  $person  The person, as read.
     * @param  PersonRequirement  $requirement  The requirement.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, mixed>
     */
    private function identity(Person $person, PersonRequirement $requirement, array $at, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $newest = null;
        foreach ($person->included->identityChecks->items ?? [] as $check) {
            $type = $check->documentType instanceof IdentityDocumentType ? $check->documentType : IdentityDocumentType::tryFrom($check->documentType);
            if ($type !== null && IdentityDocuments::isGovernmentId($type) && ($newest === null || $check->checkedAt > $newest->checkedAt)) {
                $newest = $check;
            }
        }

        return [
            'type' => RequirementType::IdentityCheck->value,
            'title' => 'ID and legal name',
            'mark' => $requirement->met ? OnboardingMark::Done : OnboardingMark::ToDo,
            'line' => match (true) {
                ! $requirement->met => 'Not checked yet.',
                $newest instanceof IdentityCheck => 'ID checked '.OnboardingWords::when($newest->checkedAt, $now, $zone).OnboardingWords::by($newest->checkedBy).' · '.IdentityDocuments::words($newest->documentType),
                default => 'ID checked.',
            },
            'action' => 'Check ID',
            'href' => $this->urls->route('portal.onboarding.identityChecks.create', $at),
            'permitted' => $this->caller->holds(PermissionKey::MembersIdentityCheckCreate),
        ];
    }

    /**
     * The steps of the fields: opened from a course, one for each field the course lists, in its order,
     * keyed by the field's token ({@see EditableFieldWords::token()}); opened with no course, the private
     * photo alone. A field's step may be pressed exactly where the person's read names it among the fields
     * of the course the caller may set (`courseFields.settable`); one the read does not name is drawn only
     * where the read gives its value, its buttons disabled, and is left out otherwise. Where the
     * organization's fields must be read to name one and their list is refused, its refusal stands once,
     * keyed `field:profileFields`, in the place of the first of them.
     *
     * @param  Person  $person  The person, as read with the course.
     * @param  ?Course  $course  The course the page was opened from; null for none.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  FormFaults  $faults  What the last press left, whose refusal of a Confirm or of Use this photo is drawn in its step.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, array<string, mixed>>
     */
    private function fields(Person $person, ?Course $course, array $at, FormFaults $faults, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        if ($course === null) {
            return ['field:privatePhoto' => $this->photo($person, $this->caller->holds(PermissionKey::MembersPrivatePhotoEdit), $at, $faults, $now, $zone)];
        }
        $settable = array_map(EditableFieldWords::token(...), $person->courseFields->settable ?? []);
        $definitions = null;
        $steps = [];
        foreach ($course->instructorEditableFields as $item) {
            $token = EditableFieldWords::token($item);
            $mayEdit = in_array($token, $settable, true);
            $field = $item->field instanceof InstructorEditableField ? $item->field : InstructorEditableField::tryFrom($item->field);
            $step = match ($field) {
                InstructorEditableField::PrivatePhoto => $person->privatePhoto === null && ! $mayEdit ? null : $this->photo($person, $mayEdit, $at, $faults, $now, $zone),
                InstructorEditableField::DateOfBirth => $person->dateOfBirth === null && ! $mayEdit ? null : $this->valueStep($token, 'Date of birth', $person->dateOfBirth === null ? null : OnboardingWords::date($person->dateOfBirth), ['dateOfBirth' => $person->dateOfBirth ?? ''], $mayEdit, $at, $faults),
                InstructorEditableField::EmergencyContact => $person->emergencyContact === null && ! $mayEdit ? null : $this->valueStep($token, 'Emergency contact', $person->emergencyContact === null ? null : implode(', ', array_filter([$person->emergencyContact->name, $person->emergencyContact->phone, $person->emergencyContact->relationship], static fn (?string $part): bool => is_string($part) && $part !== '')), $person->emergencyContact === null ? [] : ['emergencyContact[name]' => $person->emergencyContact->name, 'emergencyContact[phone]' => $person->emergencyContact->phone, 'emergencyContact[relationship]' => $person->emergencyContact->relationship ?? ''], $mayEdit, $at, $faults),
                InstructorEditableField::ProfileField => $this->profileFieldStep($person, $item, $token, $definitions, $mayEdit, $at, $faults),
                null => null,
            };
            if ($step !== null) {
                $steps[isset($step['refused']) ? 'field:profileFields' : 'field:'.$token] = $step;
            }
        }

        return $steps;
    }

    /**
     * The private photo's step: done where one is on record, though it is not required. Its button takes
     * one, or replaces the one on record; where none is on record and the person gave a photo of their
     * own, and the caller may set it, Use this photo sets the private photo from it.
     *
     * @param  Person  $person  The person, as read.
     * @param  bool  $permitted  Whether the caller may set it: opened from a course, as the read names it among the course's fields they may set; else by the private photo's own permission.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  FormFaults  $faults  What the last press left.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, mixed>
     */
    private function photo(Person $person, bool $permitted, array $at, FormFaults $faults, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $photo = $person->privatePhoto;

        return [
            'field' => InstructorEditableField::PrivatePhoto->value,
            'title' => 'Private photo',
            'mark' => $photo === null ? OnboardingMark::ToDo : OnboardingMark::Done,
            'line' => $photo === null ? 'Not taken yet. It is not required.' : 'Photo taken '.OnboardingWords::when($photo->takenAt, $now, $zone).OnboardingWords::by($photo->takenBy),
            'action' => $photo === null ? 'Take photo' : 'Replace',
            'href' => $this->urls->route('portal.onboarding.privatePhoto.edit', $at),
            'permitted' => $permitted,
            'usePhoto' => $photo === null && $person->hasPhoto === true && $permitted ? $this->urls->route('portal.onboarding.privatePhoto.fromPhoto', $at) : null,
            'refusal' => $faults->refusalFor(self::USE_PHOTO_FORM)?->message,
        ];
    }

    /**
     * The step of a field with a value: done where a value is on record, which its line shows. Confirm
     * sends the value on record as it is, and Edit opens the profile's own inputs in the modal; each sets
     * it through the course, and is drawn disabled where the read does not name it among the course's
     * fields the caller may set.
     *
     * @param  string  $token  The field's token.
     * @param  string  $title  The field's name.
     * @param  ?string  $shown  The value on record as the line shows it; null for none.
     * @param  array<string, string>  $values  The value on record as Confirm sends it, by its inputs' names; empty for none.
     * @param  bool  $permitted  Whether the read names the field among the course's fields the caller may set.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  FormFaults  $faults  What the last press left.
     * @return array<string, mixed>
     */
    private function valueStep(string $token, string $title, ?string $shown, array $values, bool $permitted, array $at, FormFaults $faults): array
    {
        return [
            'field' => $token,
            'title' => $title,
            'mark' => $shown === null ? OnboardingMark::ToDo : OnboardingMark::Done,
            'line' => $shown ?? 'Not on record. It is not required.',
            'permitted' => $permitted,
            'confirm' => $shown === null ? null : ['action' => $this->urls->route('portal.onboarding.courseFields.set', $at), 'values' => [SetCourseField::FIELD => $token, SetCourseField::CONFIRMED => '1', ...$values]],
            'edit' => $this->urls->route('portal.onboarding.courseFields.edit', [...$at, 'field' => $token]),
            'refusal' => $faults->refusalFor(self::CONFIRM_FORM.$token)?->message,
        ];
    }

    /**
     * The step of one of the organization's fields: its value read in the list of its visibility, shown by
     * its type ({@see ProfileFieldWords::shown()}) and sent by Confirm in its type's form
     * ({@see ProfileFieldInput::hidden()}), and its name from that value, or from the organization's
     * fields in use where the person has none, read once for the page. Left out where the read gives no value of it and the caller may not set it, or the
     * field cannot be named; where the organization's fields are refused, their refusal (`refused`) in
     * place of the step.
     *
     * @param  Person  $person  The person, as read.
     * @param  EditableField  $item  The course's item.
     * @param  string  $token  The field's token.
     * @param  array<string, ProfileField>|ShownRefusal|null  $definitions  The organization's fields in use by key, once read, or their refusal; null before.
     * @param  bool  $permitted  Whether the read names the field among the course's fields the caller may set.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  FormFaults  $faults  What the last press left.
     * @return ?array<string, mixed>
     */
    private function profileFieldStep(Person $person, EditableField $item, string $token, array|ShownRefusal|null &$definitions, bool $permitted, array $at, FormFaults $faults): ?array
    {
        $key = (string) $item->profileFieldKey;
        $value = null;
        foreach ([...($person->nameFields ?? []), ...($person->profileFields ?? []), ...($person->adminFields ?? [])] as $given) {
            if ($given->fieldKey === $key) {
                $value = $given;
            }
        }
        if ($value === null) {
            if (! $permitted) {
                return null;
            }
            if ($definitions === null) {
                $listed = $this->api->listProfileFields(null, self::PROFILE_FIELDS);
                if ($listed instanceof Refusal) {
                    $definitions = $this->refusals->forPerson($listed, 'listProfileFields');
                } else {
                    $definitions = [];
                    foreach ($listed->items as $definition) {
                        $definitions[$definition->key] = $definition;
                    }
                }
            }
            if ($definitions instanceof ShownRefusal) {
                return ['refused' => $definitions];
            }
            if (! isset($definitions[$key])) {
                return null;
            }
        }
        $definition = is_array($definitions) ? $definitions[$key] ?? null : null;
        $name = $value !== null ? $value->name : ($definition === null ? '' : $definition->name);
        $shown = $value === null ? '' : ProfileFieldWords::shown($value);

        return $this->valueStep($token, $name, $shown === '' ? null : $shown, $value === null ? [] : ProfileFieldInput::hidden(SetCourseField::VALUE, ProfileFieldInput::typeOf($value->type), $value->value), $permitted, $at, $faults);
    }

    /**
     * The step of a credential, titled by what it accepts: done where the server says the person meets it.
     * Where it accepts an access card, Assign card, or Assign another where one is held, opens the form in the
     * modal, drawn disabled without the permission to assign one; its line says when and by whom the newest card
     * held now was assigned, where the read gives the person's cards. Where it accepts a QR badge and is not
     * met, Scan badge reads the member's badge with the camera, as the first page's scan does
     * ({@see ScanBadge}), drawn disabled without the permission to list people, which that read asks; the
     * answer to the last scan stands in its panel.
     *
     * @param  Person  $person  The person, as read.
     * @param  PersonRequirement  $requirement  The requirement.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array<string, mixed>
     */
    private function credential(Person $person, PersonRequirement $requirement, array $at, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $accepts = OnboardingRequirements::accepts($requirement);
        $card = $accepts !== CredentialAccepts::Badge;
        $badge = $accepts !== CredentialAccepts::AccessCard;
        $cards = $person->included?->accessCards?->items;
        $newest = null;
        foreach ($cards ?? [] as $each) {
            if ($each->unassignedAt === null && ($newest === null || $each->assignedAt > $newest->assignedAt)) {
                $newest = $each;
            }
        }
        $met = $requirement->met;
        $kept = $this->feedback->kept(self::BADGE_SCANNED);
        $tone = ScanTone::tryFrom($kept['tone'] ?? '');

        return [
            'type' => RequirementType::Credential->value,
            'accepts' => $accepts->value ?? 'either',
            'title' => OnboardingRequirements::name($requirement),
            'mark' => $met ? OnboardingMark::Done : OnboardingMark::ToDo,
            'line' => match (true) {
                $card && $newest instanceof AccessCard => 'Card assigned '.OnboardingWords::when($newest->assignedAt, $now, $zone).OnboardingWords::by($newest->assignedBy),
                $met && $accepts === CredentialAccepts::AccessCard => OnboardingWords::CARD_ASSIGNED,
                $met && $accepts === CredentialAccepts::Badge => OnboardingWords::BADGE_USED,
                $met => OnboardingWords::CARD_OR_BADGE,
                $accepts === CredentialAccepts::AccessCard => OnboardingWords::NO_CARD,
                $accepts === CredentialAccepts::Badge => OnboardingWords::NO_BADGE,
                default => OnboardingWords::NO_CARD_OR_BADGE,
            },
            'card' => $card ? [
                'action' => $newest === null ? OnboardingWords::ASSIGN_CARD : OnboardingWords::ASSIGN_ANOTHER,
                'href' => $this->urls->route('portal.onboarding.accessCards.create', $at),
                'permitted' => $this->caller->holds(PermissionKey::AccessAccessCardCreate),
            ] : null,
            'scan' => $badge && $met !== true ? [
                'action' => $this->urls->route('portal.onboarding.badgeScans', $at),
                'permitted' => $this->caller->holds(PermissionKey::MembersPersonList),
                'answer' => is_string($kept['answer'] ?? null) && $tone !== null ? $kept['answer'] : null,
                'tone' => $tone,
            ] : null,
        ];
    }

    /**
     * The last step, Grant: opened from a course, the certifications it grants, titled by the course's
     * name; with no course, those entering requires, titled Orientation. Done where the person holds every
     * one of them, current: its line says when and by whom the newest of those was granted. While it is
     * not done, its line names those still to grant, and Grant opens the confirm in the modal, drawn
     * disabled, naming what is still needed, until the server says every requirement is met, and without
     * the permission to grant. Null where there is nothing to grant, or the read does not give the person's
     * certifications; a refusal of what entering requires is drawn in the row.
     *
     * @param  Person  $person  The person, as read.
     * @param  ?Course  $course  The course the page was opened from; null for none.
     * @param  list<array{id: string, name: string}>|Refusal  $granted  What the step grants, or the refusal of its read.
     * @param  array<string, string>  $at  The parameters of the routes of the person's steps.
     * @param  ?list<string>  $stillNeeded  The names of the requirements not met, in order; null where they could not be read, and Grant waits.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{title: string, mark: OnboardingMark, line: ?string, action: ?string, href: ?string, permitted: bool, waitsOn: ?string, refusal: ?string}
     */
    private function grant(Person $person, ?Course $course, array|Refusal $granted, array $at, ?array $stillNeeded, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        $holdings = $person->included?->certificationHoldings?->items;
        if ($holdings === null) {
            return null;
        }
        $title = $course === null ? 'Orientation' : $course->name;
        if ($granted instanceof Refusal) {
            return ['title' => $title, 'mark' => OnboardingMark::ToDo, 'line' => null, 'action' => null, 'href' => null, 'permitted' => true, 'waitsOn' => null, 'refusal' => $this->refusals->forPerson($granted, $course === null ? 'listCertifications' : 'readCourse')->message];
        }
        if ($granted === []) {
            return null;
        }
        $left = ShowGrant::stillToGrant($person, $granted);
        if ($left !== []) {
            return [
                'title' => $title, 'mark' => OnboardingMark::ToDo,
                'line' => 'Not granted yet: '.OnboardingWords::names(array_column($left, 'name')).'.', 'action' => 'Grant',
                'href' => $this->urls->route('portal.onboarding.grant', $at),
                'permitted' => $this->caller->holds(PermissionKey::CertificationsCertificationHoldingCreate),
                'waitsOn' => match (true) {
                    $stillNeeded === null => OnboardingWords::REQUIREMENTS_UNREAD,
                    $stillNeeded === [] => null,
                    default => OnboardingWords::stillNeeded($stillNeeded),
                }, 'refusal' => null,
            ];
        }
        $ids = array_flip(array_column($granted, 'id'));
        $newest = null;
        foreach ($holdings as $holding) {
            if (isset($ids[$holding->certification->id]) && ($newest === null || $holding->lastGrant->grantedAt > $newest->lastGrant->grantedAt)) {
                $newest = $holding;
            }
        }

        return [
            'title' => $title,
            'mark' => OnboardingMark::Done,
            'line' => $newest instanceof CertificationHolding ? 'Granted '.OnboardingWords::when($newest->lastGrant->grantedAt, $now, $zone).OnboardingWords::by($newest->lastGrant->grantedBy) : null,
            'action' => null,
            'href' => null,
            'permitted' => true,
            'waitsOn' => null,
            'refusal' => null,
        ];
    }

    /**
     * The picture of the head as a `data:` address: the private photo where one is on record, else the
     * person's own photo where the record says they have one (`hasPhoto`); null where neither is given.
     *
     * @param  Person  $person  The person, as read.
     */
    private function picture(Person $person): ?string
    {
        $file = match (true) {
            $person->privatePhoto !== null => $this->api->readPersonPrivatePhoto($person->id),
            $person->hasPhoto === true => $this->api->readPersonPhoto($person->id),
            default => null,
        };

        return $file instanceof FileAnswer ? PictureData::of($file) : null;
    }
}
