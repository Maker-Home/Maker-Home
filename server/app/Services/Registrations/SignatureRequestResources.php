<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestResource;
use App\Http\Resources\Registrations\SignatureRequestAgreement;
use App\Http\Resources\Registrations\SignatureRequestEvent;
use App\Http\Resources\Registrations\SignatureRequestPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Documents\DocumentVersionPdfs;
use App\Services\Documents\DocumentVersions;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\People\MaskedEmail;
use Psr\Clock\ClockInterface;

/**
 * The answers of signature requests (docs/design.md AGR-6, MEM-22), for one or a page in a fixed number of
 * statements for each event and each agreement: where each stands, the agreement it asks, whom it is for,
 * the parts its agreement takes for them and who still signs it, and the class with what it still asks the
 * person to sign, with the fields the staff are given beside them. A
 * request made for a person has no class and asks its own agreement; one made at a check-in tablet gives
 * what the tablet's place still asks, read now in a fixed number of statements for a page.
 */
final readonly class SignatureRequestResources
{
    /**
     * @param  SignatureRequests  $requests  Where each stands, and the signatures given through them.
     * @param  EventRepository  $repository  An event's title as it stands.
     * @param  AgreementDocuments  $agreementRepository  The current version of a request's own agreement.
     * @param  AgreementSignatures  $signatures  Who still signs an agreement for each person.
     * @param  ClockInterface  $clock  The time now.
     * @param  IntegrationKeyService  $keys  The integration key that made a request.
     * @param  DocumentVersionPdfs  $pdfs  The PDF of each version given as one.
     * @param  DocumentVersions  $versionFiles  The files each version held.
     * @param  RegistrationChecks  $checks  What each class still asks its person to sign.
     * @param  HardwareSignatureRequests  $hardwareRequests  The place of the tablet a request was made at.
     * @param  PlaceAgreementsReader  $requirements  The agreements each place requires, as a door there asks them.
     * @param  AskedAgreements  $askedAgreements  Which of them are asked of each person.
     */
    public function __construct(
        private SignatureRequests $requests,
        private EventRepository $repository,
        private AgreementDocuments $agreementRepository,
        private AgreementSignatures $signatures,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private DocumentVersionPdfs $pdfs,
        private RegistrationChecks $checks,
        private HardwareSignatureRequests $hardwareRequests,
        private PlaceAgreementsReader $requirements,
        private DocumentVersions $versionFiles,
        private AskedAgreements $askedAgreements,
    ) {}

    /**
     * The answer of one request: with its secret for the press that made it, and without one otherwise.
     *
     * @param  SignatureRequest  $request  The request.
     * @param  ?string  $secret  Its secret, given by the press that made it alone; null for every other answer.
     */
    public function one(SignatureRequest $request, #[\SensitiveParameter] ?string $secret = null): SignatureRequestResource
    {
        return $this->of([$request], $secret)[0];
    }

    /**
     * The answers of some requests, in the order given.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return list<SignatureRequestResource>
     */
    public function of(array $requests, #[\SensitiveParameter] ?string $secret = null): array
    {
        if ($requests === []) {
            return [];
        }
        $statuses = $this->requests->statusesOf($requests);
        $signatures = $this->requests->signaturesOf($requests);
        $ofCheckIns = array_values(array_filter($requests, static fn (SignatureRequest $request): bool => ! $request->isForPerson()));
        $forPeople = array_values(array_filter($requests, static fn (SignatureRequest $request): bool => $request->isForPerson()));
        $resources = $this->ofCheckIns($ofCheckIns, $statuses, $signatures, $secret) + $this->forPeople($forPeople, $statuses, $signatures, $secret);

        return array_map(static fn (SignatureRequest $request): SignatureRequestResource => $resources[$request->id], $requests);
    }

    /**
     * The answers of some requests made for a person, by their row keys.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  array<int, SignatureRequestStatus>  $statuses  Where each stands.
     * @param  array<int, AgreementSignature>  $signatures  The signatures given through them.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return array<int, SignatureRequestResource>
     */
    private function forPeople(array $requests, array $statuses, array $signatures, #[\SensitiveParameter] ?string $secret): array
    {
        if ($requests === []) {
            return [];
        }
        $personKeys = [...array_map(static fn (SignatureRequest $request): int => $request->person_id, $requests), ...array_values(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_person_id, $requests)))];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_integration_key_id, $requests));
        $agreements = Document::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->document_id, $requests))))->get()->keyBy('id')->all();
        $current = $this->agreementRepository->currentVersions(array_values($agreements));
        $signedVersions = DocumentVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->document_version_id, array_intersect_key($signatures, array_flip(array_map(static fn (SignatureRequest $request): int => $request->id, $requests)))))))->get(['id', 'document_id', 'number', 'title', 'body', 'body_format'])->keyBy('id')->all();
        $parts = $this->partsOf(array_map(static fn (SignatureRequest $request): array => [$people[$request->person_id], $agreements[$request->document_id]], $requests));
        $pdfs = $this->pdfs->of(self::givenAsPdf([...array_values($current), ...array_values($signedVersions)]));
        $files = $this->versionFiles->filesOf([...array_values($current), ...array_values($signedVersions)]);
        $places = $this->placesOf($requests, $people);

        $resources = [];
        foreach ($requests as $index => $request) {
            $person = $people[$request->person_id];
            $agreement = $agreements[$request->document_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? $current[$agreement->id] : ($signedVersions[$signature->document_version_id] ?? $current[$agreement->id]);
            $maker = $request->made_by_person_id === null ? null : ($people[$request->made_by_person_id] ?? null);
            $resources[$request->id] = new SignatureRequestResource(
                $request->publicId(),
                $statuses[$request->id],
                $request->expires_at,
                SignatureRequestAgreement::of($agreement, $version, $pdfs[$version->id] ?? null, $files[$version->id] ?? []),
                $person->display_name,
                $parts[$index]['stillToSign'],
                $parts[$index]['signers'],
                null,
                $places[$request->id] ?? null,
                $secret,
                null,
                $request->delivery,
                $maker === null ? null : Reference::of($maker),
                $request->created_at,
                $request->sent_to_address === null ? null : MaskedEmail::of($request->sent_to_address),
                $request->address_typed,
                $signature?->signed_at,
                $request->made_by_integration_key_id === null ? null : ($keys[$request->made_by_integration_key_id] ?? null),
                $person,
            );
        }

        return $resources;
    }

    /**
     * The answers of some check-ins' requests, by their row keys.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  array<int, SignatureRequestStatus>  $statuses  Where each stands.
     * @param  array<int, AgreementSignature>  $signatures  The signatures given through them.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return array<int, SignatureRequestResource>
     */
    private function ofCheckIns(array $requests, array $statuses, array $signatures, #[\SensitiveParameter] ?string $secret): array
    {
        if ($requests === []) {
            return [];
        }
        $checkIns = EventCheckIn::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => (int) $request->event_check_in_id, $requests))))->get()->keyBy('id')->all();
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $checkIns))))->get()->keyBy('id')->all();
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id')->all();
        $meetings = EventMeeting::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_meeting_id, $checkIns))))->get()->keyBy('id')->all();
        $personKeys = [...array_map(static fn (Registration $registration): int => $registration->person_id, $registrations), ...array_values(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_person_id, $requests)))];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_integration_key_id, $requests));
        $signedVersions = DocumentVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->document_version_id, array_intersect_key($signatures, array_flip(array_map(static fn (SignatureRequest $request): int => $request->id, $requests)))))))->get(['id', 'document_id', 'number', 'title', 'body', 'body_format'])->keyBy('id')->all();
        $titles = [];
        $toSign = [];
        foreach ($events as $event) {
            $titles[$event->id] = $this->repository->rulesOf($event)->title;
            $atEvent = array_filter($registrations, static fn (Registration $registration): bool => $registration->event_id === $event->id);
            $toSign[$event->id] = $this->checks->toSignOfPeople($event, array_values(array_intersect_key($people, array_flip(array_map(static fn (Registration $registration): int => $registration->person_id, $atEvent)))));
        }
        $askedVersions = $this->requests->askedVersionsOf($requests);
        $agreementRowKeys = array_map(static fn (DocumentVersion $version): int => $version->document_id, [...array_values($askedVersions), ...array_values($signedVersions)]);
        $agreements = Document::query()->whereKey(array_values(array_unique($agreementRowKeys)))->get()->keyBy('id')->all();

        $asked = [];
        foreach ($requests as $index => $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id];
            $registration = $registrations[$checkIn->event_registration_id];
            $event = $events[$registration->event_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? ($askedVersions[$request->id] ?? null) : ($signedVersions[$signature->document_version_id] ?? null);
            $asked[$index] = [$people[$registration->person_id], $version === null ? null : ($agreements[$version->document_id] ?? null)];
        }
        $parts = $this->partsOf($asked);
        $pdfs = $this->pdfs->of(self::givenAsPdf([...array_values($askedVersions), ...array_values($signedVersions)]));
        $files = $this->versionFiles->filesOf([...array_values($askedVersions), ...array_values($signedVersions)]);

        $resources = [];
        foreach ($requests as $index => $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id];
            $registration = $registrations[$checkIn->event_registration_id];
            $event = $events[$registration->event_id];
            $person = $people[$registration->person_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? ($askedVersions[$request->id] ?? null) : ($signedVersions[$signature->document_version_id] ?? null);
            $agreement = $asked[$index][1];
            $maker = $request->made_by_person_id === null ? null : ($people[$request->made_by_person_id] ?? null);
            $resources[$request->id] = new SignatureRequestResource(
                $request->publicId(),
                $statuses[$request->id],
                $request->expires_at,
                $version === null || $agreement === null ? null : SignatureRequestAgreement::of($agreement, $version, $pdfs[$version->id] ?? null, $files[$version->id] ?? []),
                $person->display_name,
                $parts[$index]['stillToSign'],
                $parts[$index]['signers'],
                new SignatureRequestEvent($event->publicId(), $titles[$event->id], $meetings[$checkIn->event_meeting_id]->starts_at, $toSign[$event->id][$person->id] ?? []),
                null,
                $secret,
                $checkIn->publicId(),
                $request->delivery,
                $maker === null ? null : Reference::of($maker),
                $request->created_at,
                $request->sent_to_address === null ? null : MaskedEmail::of($request->sent_to_address),
                $request->address_typed,
                $signature?->signed_at,
                $request->made_by_integration_key_id === null ? null : ($keys[$request->made_by_integration_key_id] ?? null),
                $event,
            );
        }

        return $resources;
    }

    /**
     * What the place of the check-in tablet each of some requests made for a person was made at still asks
     * its person to sign now, for those made at a tablet, read in a fixed number of statements however many:
     * the place of the tablet the request's key stands for, each agreement it requires that is asked of the person
     * (AGR-4) and they are not current in, in the place's order, with who still signs it, as a class's check-in gives it. A request
     * whose key or tablet is gone asks nothing.
     *
     * @param  list<SignatureRequest>  $requests  The requests, each made for a person.
     * @param  array<int, Person>  $people  Their people, by their row keys.
     * @return array<int, SignatureRequestPlace> By the requests' row keys; one not made at a tablet is left out.
     */
    private function placesOf(array $requests, array $people): array
    {
        $atHardware = array_values(array_filter($requests, static fn (SignatureRequest $request): bool => $request->isMadeAtHardware()));
        if ($atHardware === []) {
            return [];
        }
        $chains = $this->hardwareRequests->chainsOfKeys(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => (int) $request->made_by_integration_key_id, $atHardware))));
        $keyKeys = array_keys($chains);
        $each = $keyKeys === [] ? [] : $this->requirements->agreementsOfEach(array_values($chains));
        $agreementsOf = [];
        foreach ($keyKeys as $index => $keyKey) {
            $agreementsOf[$keyKey] = $each[$index] ?? [];
        }
        $documents = [];
        foreach ($agreementsOf as $agreements) {
            foreach ($agreements as $agreement) {
                $documents[$agreement->id] = $agreement;
            }
        }
        $versions = $this->agreementRepository->currentVersions(array_values($documents));
        $askedOfEach = $documents === [] ? [] : $this->askedAgreements->ofEach(array_map(static fn (SignatureRequest $request): Person => $people[$request->person_id], $atHardware), array_values($documents));
        $asked = [];
        $of = [];
        foreach ($atHardware as $request) {
            foreach ($agreementsOf[(int) $request->made_by_integration_key_id] ?? [] as $agreement) {
                if (! $askedOfEach[$request->person_id][$agreement->id]) {
                    continue;
                }
                $of[] = [$request->id, $agreement];
                $asked[] = [$people[$request->person_id], $agreement];
            }
        }
        $parts = $this->signatures->partsOfEach($asked, $this->clock->now());
        $toSign = [];
        foreach ($of as $index => [$requestKey, $agreement]) {
            if ($parts[$index]['stillToSign'] !== []) {
                $toSign[$requestKey][] = new CheckInToSign($agreement->publicId(), $versions[$agreement->id]->title, $parts[$index]['stillToSign'], $parts[$index]['signers']);
            }
        }
        $places = [];
        foreach ($atHardware as $request) {
            $places[$request->id] = new SignatureRequestPlace($toSign[$request->id] ?? []);
        }

        return $places;
    }

    /**
     * Of some versions, those given as a PDF, each once, whose files are read for them all in one statement.
     *
     * @param  list<DocumentVersion>  $versions  The versions.
     * @return list<DocumentVersion>
     */
    private static function givenAsPdf(array $versions): array
    {
        $given = [];
        foreach ($versions as $version) {
            if ($version->body_format === DocumentBodyFormat::Pdf) {
                $given[$version->id] = $version;
            }
        }

        return array_values($given);
    }

    /**
     * The parts the agreement each of some requests asks takes for its person now, and who of them still
     * signs, read once for them all: the person first, then a parent or guardian; who still signs is empty
     * once they are current, and both are empty where the request asks no agreement.
     *
     * @param  array<int, array{0: Person, 1: ?Document}>  $asked  Each request's person and agreement, by the requests' places in the list.
     * @return array<int, array{signers: list<AgreementSigner>, stillToSign: list<AgreementSigner>}> By the same places.
     */
    private function partsOf(array $asked): array
    {
        $known = array_filter($asked, static fn (array $pair): bool => $pair[1] !== null);
        /** @var array<int, array{0: Person, 1: Document}> $known */
        $parts = $this->signatures->partsOfEach($known, $this->clock->now());

        $each = [];
        foreach (array_keys($asked) as $index) {
            $each[$index] = $parts[$index] ?? ['signers' => [], 'stillToSign' => []];
        }

        return $each;
    }
}
