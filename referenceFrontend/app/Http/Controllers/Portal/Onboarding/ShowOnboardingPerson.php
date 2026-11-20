<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\AccessCard;
use App\ApiClient\AgreementSignature;
use App\ApiClient\ApiClient;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationList;
use App\ApiClient\CertificationState;
use App\ApiClient\FileAnswer;
use App\ApiClient\IdentityCheck;
use App\ApiClient\IdentityDocumentType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\OnboardingMark;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\IdentityDocuments;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\OnboardingWords;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/onboarding/{personId}`: one person's onboarding (docs/design.md MEM-22, MEM-13, MEM-18,
 * AGR-5, AGR-6, CERT-15, ACC-18, POR-12), made for a phone held beside them. It reads the person once with the
 * records the steps need (`readPerson` with their agreements, their ID checks, their access cards, their
 * certifications and their signature requests), what
 * entering requires (`listCertifications` with `requiredToEnter`), and their orientation photo, or their
 * own photo where they have none, drawn inline.
 *
 * The head ({@see self::HEAD}) shows the photo, the display name, the legal name beside it where the two
 * differ, since the ID check compares it with the ID, and the standing; nothing else of the record is
 * drawn. Under it the steps ({@see self::STEPS}), each read from its record, so a second admin sees what
 * the first did: the agreements, the ID check with the legal name, the orientation photo, the access
 * card where the organization's hardware reads cards (`readOrganization`'s `readsAccessCards`, through
 * {@see OrganizationTime}, which reads it once a request) and, where entering requires any certification,
 * the orientation that grants it. A step left out is not counted in "{n} of {m} done". A step whose record the read does
 * not give this person is left out, as the record is. Each step's button opens its form in the modal,
 * naming the parts a save redraws, and is drawn disabled where the person lacks the permission it asks.
 *
 * Step 1, while an agreement is not signed, has Show code to sign, which makes a code for the person to
 * scan with their own phone for the first agreement not signed, in the record's order, and under More,
 * Email the link and Record paper signature. The code's panel ({@see self::CODE}) stands between the head
 * and the steps, empty with no code kept ({@see OnboardingSignatureRequests}). While a request of the
 * code is shown on the page, the steps read themselves again every few seconds, with the code's part, so
 * a signature on the person's phone turns the row without a reload; an emailed link alone reads nothing.
 * Step 4 has Assign card, or Assign another where one is held, which opens its form in the modal.
 * Step 5 has Grant, which opens the confirm, drawn disabled until the ID is checked where step 2 is drawn.
 *
 * Opened from a class of an Onboarding course ({@see self::FROM_CLASS} and {@see self::FROM_MEETING} in
 * the address, App\Services\Portal\OnboardingRosterScreen), the page reads that class (`readEvent`) and
 * draws "Back to {class}" above the steps, leading to the class's page at the same meeting; where the class
 * cannot be read, or the page was opened from the tool's own first page, it draws no such link.
 *
 * A person under 18 signs their own part and a parent or guardian theirs (AGR-8). Where no age is on
 * record (no date of birth and no age saved), step 1 first asks "Is {name} 18 or older?", with 18 or
 * older and Under 18, each saving the answer in place ({@see SaveStatedAge}) and then drawing the step as
 * it is for that answer; until then neither the code nor the link is offered. For a person under 18 the
 * line says both parts are needed and which is still to sign, as the steps are read again.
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

    /** What Grant says while the ID is not checked. */
    public const string CHECK_ID_FIRST = 'Check the ID first.';

    /** The field of the address that names the class the page was opened from. */
    public const string FROM_CLASS = 'class';

    /** The field of the address that names the meeting of that class the page leads back to. */
    public const string FROM_MEETING = 'meeting';

    /** What an id in the address looks like. */
    private const string ID = '/^[A-Za-z0-9]{22}$/';

    /** The most certifications required to enter read: the largest page the API gives. */
    private const int REQUIRED = 200;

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
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key each press carries.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId, implode(',', [PersonInclude::Agreements->value, PersonInclude::IdentityChecks->value, PersonInclude::AccessCards->value, PersonInclude::CertificationHoldings->value, PersonInclude::SignatureRequests->value]));
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }
        $required = $this->api->listCertifications(requiredToEnter: true, limit: self::REQUIRED);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $zone = $this->organization->zone();
        $signing = $this->signing->of($request, $person->id, $person->included?->signatureRequests?->items, $this->caller->holds(PermissionKey::MembersAgreementRecordPaper), $now, $zone);
        $identity = $this->identity($person, $now, $zone);
        $steps = array_filter([
            'agreements' => $this->agreements($request, $person, $signing['sent'], $now, $zone),
            'identity' => $identity,
            'photo' => $this->photo($person, $now, $zone),
            'card' => $this->card($person, $now, $zone),
            'orientation' => $this->orientation($person, $required, $identity === null ? null : $identity['mark'] === OnboardingMark::Done, $now, $zone),
        ], static fn (?array $step): bool => $step !== null);

        return new Response($this->views->make('portal.onboarding.person', [
            'person' => $person,
            'legalName' => is_string($person->legalName) && $person->legalName !== '' && $person->legalName !== $person->displayName ? $person->legalName : null,
            'picture' => $this->picture($person),
            'steps' => $steps,
            'done' => count(array_filter($steps, static fn (array $step): bool => $step['mark'] === OnboardingMark::Done)),
            'back' => $this->urls->route('portal.onboarding'),
            'fromClass' => $this->fromClass($request),
            'signing' => $signing,
        ])->render());
    }

    /**
     * "Back to {class}": the class the page was opened from, by its title, and its page at the meeting
     * named; null where the address names no class, or the class cannot be read.
     *
     * @param  Request  $request  The request, whose address may name the class and the meeting.
     * @return ?array{words: string, href: string}
     */
    private function fromClass(Request $request): ?array
    {
        $eventId = $request->query(self::FROM_CLASS);
        if (! is_string($eventId) || preg_match(self::ID, $eventId) !== 1) {
            return null;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return null;
        }
        $meetingId = $request->query(self::FROM_MEETING);

        return [
            'words' => 'Back to '.$event->title,
            'href' => is_string($meetingId) && preg_match(self::ID, $meetingId) === 1
                ? $this->urls->route('portal.teaching.meeting', ['eventId' => $event->id, 'meetingId' => $meetingId])
                : $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
        ];
    }

    /**
     * Step 1, the agreements: done where the person is current in every agreement their record lists. Its
     * line names the newest signature and how it was made, or the agreements not signed and where the
     * newest open link went. While one is not signed, its button is Show code to sign, a press that makes a
     * code for the first not signed, in the record's order, and its More holds Email the link and Record
     * paper signature, each opening its form in the modal. Null where the read does not give the agreements.
     * Where the server refused a code for want of an age, the step asks it ({@see self::ageQuestion()}): `age` holds the
     * question, and neither the code nor the link is offered until it is answered. For a person under 18
     * the line adds that both parts are needed, and which is still to sign.
     *
     * @param  Request  $request  The request, for the key Show code to sign carries.
     * @param  Person  $person  The person, as read.
     * @param  ?string  $sent  Where the newest open link went, as a sentence; null where none is open.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: string, permitted: bool, code: ?array{action: string, key: string, documentId: string}, age: ?array{question: string, action: string, permitted: bool}, more: list<array{words: string, href: string, permitted: bool}>}
     */
    private function agreements(Request $request, Person $person, ?string $sent, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        $agreements = $person->included?->agreements?->items;
        if ($agreements === null) {
            return null;
        }
        $pending = array_values(array_filter($agreements, static fn (PersonAgreement $agreement): bool => ! $agreement->current));
        $newest = null;
        $newestOf = null;
        foreach ($agreements as $agreement) {
            foreach ($agreement->signatures as $signature) {
                if (! $signature->voided && ($newest === null || $signature->signedAt > $newest->signedAt)) {
                    $newest = $signature;
                    $newestOf = $agreement->title;
                }
            }
        }
        $done = $pending === [];
        $minor = ! $done && MinorSignatures::isMinors($pending[0]);
        $faults = FormFaults::fromSession($request->session());
        $ageNeeded = $faults->refusalFor(OnboardingSignatureRequests::CODE_FORM)?->code === RefusalCode::AgeNeeded->value || $faults->refusalFor(self::AGE_FORM) !== null;
        $age = $done || ! $ageNeeded ? null : $this->ageQuestion($person);
        $line = $done
            ? ($newest instanceof AgreementSignature ? $newestOf.' signed '.OnboardingWords::when($newest->signedAt, $now, $zone).', '.OnboardingWords::how($newest->place) : null)
            : 'Not signed: '.implode(', ', array_map(static fn (PersonAgreement $agreement): string => $agreement->title, $pending)).'.'
                .($minor ? ' Both '.$person->displayName.' and a parent or guardian sign. '.MinorSignatures::stillToSignLine($pending[0], $person->displayName) : '')
                .($sent === null ? '' : ' '.$sent);
        $permitted = $this->caller->holds(PermissionKey::MembersAgreementRecordPaper);
        $at = ['personId' => $person->id];
        $paper = ['words' => 'Record paper signature', 'href' => $this->urls->route('portal.onboarding.paperSignatures.create', $at), 'permitted' => $permitted];

        return [
            'mark' => $done ? OnboardingMark::Done : OnboardingMark::ToDo,
            'line' => $line,
            'action' => $done ? null : 'Show code to sign',
            'href' => $this->urls->route('portal.onboarding.paperSignatures.create', $at),
            'permitted' => $permitted,
            'age' => $age,
            'code' => $done || $age !== null ? null : [
                'action' => $this->urls->route('portal.onboarding.signatureRequests', $at),
                'key' => $this->keys->forForm($request, OnboardingSignatureRequests::CODE_FORM),
                'documentId' => $pending[0]->documentId,
            ],
            'more' => match (true) {
                $done => [],
                $age !== null => [$paper],
                default => [['words' => 'Email the link', 'href' => $this->urls->route('portal.onboarding.signatureRequests.email', $at), 'permitted' => $permitted], $paper],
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
     * @return array{question: string, action: string, permitted: bool}
     */
    private function ageQuestion(Person $person): array
    {
        return [
            'question' => 'Is '.$person->displayName.' 18 or older?',
            'action' => $this->urls->route('portal.onboarding.statedAge', ['personId' => $person->id]),
            'permitted' => $this->caller->holds(PermissionKey::MembersPersonCorrect),
        ];
    }

    /**
     * Step 2, the ID and the legal name: done where a check of a government ID is on record. Its line
     * says when and by whom the newest was made, and on which document; its button checks the ID, with the
     * legal name. Null where the read does not give the checks.
     *
     * @param  Person  $person  The person, as read.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: string, permitted: bool}
     */
    private function identity(Person $person, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        $checks = $person->included?->identityChecks?->items;
        if ($checks === null) {
            return null;
        }
        $newest = null;
        foreach ($checks as $check) {
            $type = $check->documentType instanceof IdentityDocumentType ? $check->documentType : IdentityDocumentType::tryFrom($check->documentType);
            if ($type !== null && IdentityDocuments::isGovernmentId($type) && ($newest === null || $check->checkedAt > $newest->checkedAt)) {
                $newest = $check;
            }
        }

        return [
            'mark' => $newest === null ? OnboardingMark::ToDo : OnboardingMark::Done,
            'line' => $newest instanceof IdentityCheck
                ? 'ID checked '.OnboardingWords::when($newest->checkedAt, $now, $zone).OnboardingWords::by($newest->checkedBy).' · '.IdentityDocuments::words($newest->documentType)
                : 'Not checked yet.',
            'action' => 'Check ID',
            'href' => $this->urls->route('portal.onboarding.identityChecks.create', ['personId' => $person->id]),
            'permitted' => $this->caller->holds(PermissionKey::MembersIdentityCheckRecord),
        ];
    }

    /**
     * Step 3, the orientation photo: done where one is on record, though it is not required. Its button
     * takes one, or replaces the one on record.
     *
     * @param  Person  $person  The person, as read.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array{mark: OnboardingMark, line: ?string, action: ?string, href: string, permitted: bool}
     */
    private function photo(Person $person, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $photo = $person->orientationPhoto;

        return [
            'mark' => $photo === null ? OnboardingMark::ToDo : OnboardingMark::Done,
            'line' => $photo === null ? 'Not taken yet. It is not required.' : 'Photo taken '.OnboardingWords::when($photo->takenAt, $now, $zone).OnboardingWords::by($photo->takenBy),
            'action' => $photo === null ? 'Take photo' : 'Replace',
            'href' => $this->urls->route('portal.onboarding.orientationPhoto.edit', ['personId' => $person->id]),
            'permitted' => $this->caller->holds(PermissionKey::MembersOrientationPhotoSet),
        ];
    }

    /**
     * Step 4, the access card, drawn only where the organization's hardware reads access cards, as
     * readOrganization answers it; null otherwise, so the step is no part of onboarding there. Done where
     * the person holds a card assigned now: its line says when and by whom the newest of those was
     * assigned. Its button, Assign card or Assign another, opens the form in the modal, drawn disabled
     * without the permission to assign one. Where the read gives the caller none of the person's cards,
     * which it leaves out for a caller who may not see them, the line says so in place of what they hold.
     *
     * @param  Person  $person  The person, as read.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: string, permitted: bool}
     */
    private function card(Person $person, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        if ($this->organization->organization()?->readsAccessCards !== true) {
            return null;
        }
        $cards = $person->included?->accessCards?->items;
        $newest = null;
        foreach ($cards ?? [] as $card) {
            if ($card->unassignedAt === null && ($newest === null || $card->assignedAt > $newest->assignedAt)) {
                $newest = $card;
            }
        }

        return [
            'mark' => $newest === null ? OnboardingMark::ToDo : OnboardingMark::Done,
            'line' => match (true) {
                $cards === null => OnboardingWords::CARDS_NOT_SHOWN,
                $newest instanceof AccessCard => 'Card assigned '.OnboardingWords::when($newest->assignedAt, $now, $zone).OnboardingWords::by($newest->assignedBy),
                default => OnboardingWords::NO_CARD,
            },
            'action' => $newest === null ? OnboardingWords::ASSIGN_CARD : OnboardingWords::ASSIGN_ANOTHER,
            'href' => $this->urls->route('portal.onboarding.accessCards.create', ['personId' => $person->id]),
            'permitted' => $this->caller->holds(PermissionKey::AccessAccessCardAssign),
        ];
    }

    /**
     * Step 5, the orientation: done where the person holds every certification required to enter, current.
     * Its line says when and by whom the newest of those was granted. While it is not done, Grant opens the
     * confirm in the modal, drawn disabled until the ID is checked, and without the permission to grant.
     * Null where entering requires nothing, or the read does not give the person's certifications; a
     * refusal of what entering requires is drawn in the row.
     *
     * @param  Person  $person  The person, as read.
     * @param  CertificationList|Refusal  $required  What entering requires, as the API answered.
     * @param  ?bool  $checked  Whether the ID is checked, step 2 done; null where step 2 is not drawn, so
     *                          Grant waits on nothing and the server's refusal says what is needed.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: ?string, permitted: bool, waitsOn: ?string, refusal: ?string}
     */
    private function orientation(Person $person, CertificationList|Refusal $required, ?bool $checked, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        $holdings = $person->included?->certificationHoldings?->items;
        if ($holdings === null || ($required instanceof CertificationList && $required->items === [])) {
            return null;
        }
        if ($required instanceof Refusal) {
            return ['mark' => OnboardingMark::ToDo, 'line' => null, 'action' => null, 'href' => null, 'permitted' => true, 'waitsOn' => null, 'refusal' => $this->refusals->forPerson($required, 'listCertifications')->message];
        }
        $held = [];
        foreach ($holdings as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if ($state === CertificationState::Current || $state === CertificationState::DueForRenewal) {
                $held[$holding->certification->id] = $holding;
            }
        }
        $newest = null;
        foreach ($required->items as $certification) {
            $holding = $held[$certification->id] ?? null;
            if (! $holding instanceof CertificationHolding) {
                return [
                    'mark' => OnboardingMark::ToDo, 'line' => 'Not granted yet.', 'action' => 'Grant',
                    'href' => $this->urls->route('portal.onboarding.orientation.grant', ['personId' => $person->id]),
                    'permitted' => $this->caller->holds(PermissionKey::CertificationsHoldingGrant),
                    'waitsOn' => $checked === false ? self::CHECK_ID_FIRST : null, 'refusal' => null,
                ];
            }
            if ($newest === null || $holding->lastGrant->grantedAt > $newest->lastGrant->grantedAt) {
                $newest = $holding;
            }
        }

        return [
            'mark' => OnboardingMark::Done,
            'line' => 'Granted '.OnboardingWords::when($newest->lastGrant->grantedAt, $now, $zone).OnboardingWords::by($newest->lastGrant->grantedBy),
            'action' => null,
            'href' => null,
            'permitted' => true,
            'waitsOn' => null,
            'refusal' => null,
        ];
    }

    /**
     * The picture of the head as a `data:` address: the orientation photo where one is on record, else the
     * person's own photo where the record says they have one (`hasPhoto`); null where neither is given.
     *
     * @param  Person  $person  The person, as read.
     */
    private function picture(Person $person): ?string
    {
        $file = match (true) {
            $person->orientationPhoto !== null => $this->api->readPersonOrientationPhoto($person->id),
            $person->hasPhoto === true => $this->api->readPersonPhoto($person->id),
            default => null,
        };

        return $file instanceof FileAnswer ? PictureData::of($file) : null;
    }
}
