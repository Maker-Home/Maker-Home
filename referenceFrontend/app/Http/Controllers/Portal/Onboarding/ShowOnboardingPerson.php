<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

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
use App\Enums\OnboardingMark;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Support\IdentityDocuments;
use App\Support\Portal\OnboardingWords;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/onboarding/{personId}`: one person's onboarding (docs/design.md MEM-22, MEM-13, MEM-18,
 * AGR-5, CERT-15, POR-12), made for a phone held beside them. It reads the person once with the records
 * the steps need (`readPerson` with their agreements, their ID checks and their certifications), what
 * entering requires (`listCertifications` with `requiredToEnter`), and their orientation photo, or their
 * own photo where they have none, drawn inline.
 *
 * The head ({@see self::HEAD}) shows the photo, the display name, the legal name beside it where the two
 * differ, since the ID check compares it with the ID, and the standing; nothing else of the record is
 * drawn. Under it the steps ({@see self::STEPS}), each read from its record, so a second admin sees what
 * the first did: the agreements, the ID check with the legal name, the orientation photo and, where
 * entering requires any certification, the orientation that grants it. A step whose record the read does
 * not give this person is left out, as the record is. Each step's button opens its form in the modal,
 * naming the parts a save redraws, and is drawn disabled where the person lacks the permission it asks.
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
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $person = $this->api->readPerson($personId, implode(',', [PersonInclude::Agreements->value, PersonInclude::IdentityChecks->value, PersonInclude::CertificationHoldings->value]));
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }
        $required = $this->api->listCertifications(requiredToEnter: true, limit: self::REQUIRED);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $zone = $this->organization->zone();
        $steps = array_filter([
            'agreements' => $this->agreements($person, $now, $zone),
            'identity' => $this->identity($person, $now, $zone),
            'photo' => $this->photo($person, $now, $zone),
            'orientation' => $this->orientation($person, $required, $now, $zone),
        ], static fn (?array $step): bool => $step !== null);

        return new Response($this->views->make('portal.onboarding.person', [
            'person' => $person,
            'legalName' => is_string($person->legalName) && $person->legalName !== '' && $person->legalName !== $person->displayName ? $person->legalName : null,
            'picture' => $this->picture($person),
            'steps' => $steps,
            'done' => count(array_filter($steps, static fn (array $step): bool => $step['mark'] === OnboardingMark::Done)),
            'back' => $this->urls->route('portal.onboarding'),
        ])->render());
    }

    /**
     * Step 1, the agreements: done where the person is current in every agreement their record lists. Its
     * line names the newest signature and how it was made, or the agreements not signed; its button
     * records a paper signature of one not signed. Null where the read does not give the agreements.
     *
     * @param  Person  $person  The person, as read.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: string, permitted: bool}
     */
    private function agreements(Person $person, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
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
                    $newestOf = $agreement->name;
                }
            }
        }
        $done = $pending === [];
        $line = $done
            ? ($newest instanceof AgreementSignature ? $newestOf.' signed '.OnboardingWords::when($newest->signedAt, $now, $zone).', '.OnboardingWords::how($newest->place) : null)
            : 'Not signed: '.implode(', ', array_map(static fn (PersonAgreement $agreement): string => $agreement->name, $pending)).'.';

        return [
            'mark' => $done ? OnboardingMark::Done : OnboardingMark::ToDo,
            'line' => $line,
            'action' => $done ? null : 'Record paper signature',
            'href' => $this->urls->route('portal.onboarding.paperSignatures.create', ['personId' => $person->id]),
            'permitted' => $this->caller->holds(PermissionKey::MembersAgreementRecordPaper),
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
     * Step 5, the orientation: done where the person holds every certification required to enter, current.
     * Its line says when and by whom the newest of those was granted. It has no button here. Null where
     * entering requires nothing, or the read does not give the person's certifications; a refusal of what
     * entering requires is drawn in the row.
     *
     * @param  Person  $person  The person, as read.
     * @param  CertificationList|Refusal  $required  What entering requires, as the API answered.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?array{mark: OnboardingMark, line: ?string, action: ?string, href: ?string, permitted: bool, refusal: ?string}
     */
    private function orientation(Person $person, CertificationList|Refusal $required, \DateTimeImmutable $now, \DateTimeZone $zone): ?array
    {
        $holdings = $person->included?->certificationHoldings?->items;
        if ($holdings === null || ($required instanceof CertificationList && $required->items === [])) {
            return null;
        }
        if ($required instanceof Refusal) {
            return ['mark' => OnboardingMark::ToDo, 'line' => null, 'action' => null, 'href' => null, 'permitted' => true, 'refusal' => $this->refusals->forPerson($required, 'listCertifications')->message];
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
                return ['mark' => OnboardingMark::ToDo, 'line' => 'Not granted yet.', 'action' => null, 'href' => null, 'permitted' => true, 'refusal' => null];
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
            'refusal' => null,
        ];
    }

    /**
     * The picture of the head as a `data:` address: the orientation photo where one is on record, else the
     * person's own photo; null where neither is given.
     *
     * @param  Person  $person  The person, as read.
     */
    private function picture(Person $person): ?string
    {
        $file = $person->orientationPhoto !== null ? $this->api->readPersonOrientationPhoto($person->id) : $this->api->readPersonPhoto($person->id);

        return $file instanceof FileAnswer ? PictureData::of($file) : null;
    }
}
