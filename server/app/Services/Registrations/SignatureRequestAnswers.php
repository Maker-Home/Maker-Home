<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Http\Resources\Registrations\SignatureRequestAgreement;
use App\Http\Resources\Registrations\SignatureRequestEvent;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Events\EventBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\People\MaskedEmail;
use Psr\Clock\ClockInterface;

/**
 * The answers of signature requests (docs/design.md AGR-6, MEM-22), for one or a page in a fixed number of
 * statements for each event and each agreement: where each stands, the agreement it asks, whom it is for,
 * the parts its agreement takes for them and who still signs it, and the class, with the fields the staff are given beside them. A
 * request made for a person has no class and asks its own agreement.
 */
final readonly class SignatureRequestAnswers
{
    /**
     * @param  SignatureRequests  $requests  Where each stands, and the signatures given through them.
     * @param  RegistrationChecks  $checks  The waiver an event asks now.
     * @param  EventBook  $book  An event's title as it stands.
     * @param  AgreementBook  $agreementBook  The current version of a request's own agreement.
     * @param  AgreementSignatures  $signatures  Who still signs an agreement for each person.
     * @param  ClockInterface  $clock  The time now.
     * @param  IntegrationKeyService  $keys  The integration key that made a request.
     */
    public function __construct(
        private SignatureRequests $requests,
        private RegistrationChecks $checks,
        private EventBook $book,
        private AgreementBook $agreementBook,
        private AgreementSignatures $signatures,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer of one request: with its secret for the press that made it, and without one otherwise.
     *
     * @param  SignatureRequest  $request  The request.
     * @param  ?string  $secret  Its secret, given by the press that made it alone; null for every other answer.
     */
    public function one(SignatureRequest $request, #[\SensitiveParameter] ?string $secret = null): SignatureRequestAnswer
    {
        return $this->of([$request], $secret)[0];
    }

    /**
     * The answers of some requests, in the order given.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return list<SignatureRequestAnswer>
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
        $answers = $this->ofCheckIns($ofCheckIns, $statuses, $signatures, $secret) + $this->forPeople($forPeople, $statuses, $signatures, $secret);

        return array_map(static fn (SignatureRequest $request): SignatureRequestAnswer => $answers[$request->id], $requests);
    }

    /**
     * The answers of some requests made for a person, by their row keys.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  array<int, SignatureRequestStatus>  $statuses  Where each stands.
     * @param  array<int, AgreementSignature>  $signatures  The signatures given through them.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return array<int, SignatureRequestAnswer>
     */
    private function forPeople(array $requests, array $statuses, array $signatures, #[\SensitiveParameter] ?string $secret): array
    {
        if ($requests === []) {
            return [];
        }
        $personKeys = [...array_map(static fn (SignatureRequest $request): int => $request->person_id, $requests), ...array_values(array_filter(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_person_id, $requests)))];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $keys = $this->keys->publicIdsOf(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_integration_key_id, $requests));
        $agreements = Agreement::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->agreement_id, $requests))))->get()->keyBy('id')->all();
        $current = $this->agreementBook->currentVersions(array_values($agreements));
        $signedVersions = AgreementVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->agreement_version_id, array_intersect_key($signatures, array_flip(array_map(static fn (SignatureRequest $request): int => $request->id, $requests)))))))->get(['id', 'agreement_id', 'number'])->keyBy('id')->all();
        $parts = $this->partsOf(array_map(static fn (SignatureRequest $request): array => [$people[$request->person_id], $agreements[$request->agreement_id]], $requests));

        $answers = [];
        foreach ($requests as $index => $request) {
            $person = $people[$request->person_id];
            $agreement = $agreements[$request->agreement_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? $current[$agreement->id] : ($signedVersions[$signature->agreement_version_id] ?? $current[$agreement->id]);
            $maker = $request->made_by_person_id === null ? null : ($people[$request->made_by_person_id] ?? null);
            $answers[$request->id] = new SignatureRequestAnswer(
                $request->publicId(),
                $statuses[$request->id],
                $request->expires_at,
                new SignatureRequestAgreement($agreement->key, $version->number, $agreement->name),
                $person->display_name,
                $parts[$index]['stillToSign'],
                $parts[$index]['signers'],
                null,
                $secret,
                null,
                $request->delivery,
                $maker === null ? null : PersonSummary::of($maker),
                $request->created_at,
                $request->sent_to_address === null ? null : MaskedEmail::of($request->sent_to_address),
                $request->address_typed,
                $signature?->signed_at,
                $request->made_by_integration_key_id === null ? null : ($keys[$request->made_by_integration_key_id] ?? null),
                $person,
            );
        }

        return $answers;
    }

    /**
     * The answers of some check-ins' requests, by their row keys.
     *
     * @param  list<SignatureRequest>  $requests  The requests.
     * @param  array<int, SignatureRequestStatus>  $statuses  Where each stands.
     * @param  array<int, AgreementSignature>  $signatures  The signatures given through them.
     * @param  ?string  $secret  The secret of the one request, given by the press that made it alone; null otherwise.
     * @return array<int, SignatureRequestAnswer>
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
        $keys = $this->keys->publicIdsOf(array_map(static fn (SignatureRequest $request): ?int => $request->made_by_integration_key_id, $requests));
        $signedVersions = AgreementVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->agreement_version_id, array_intersect_key($signatures, array_flip(array_map(static fn (SignatureRequest $request): int => $request->id, $requests)))))))->get(['id', 'agreement_id', 'number'])->keyBy('id')->all();
        $waivers = [];
        $titles = [];
        foreach ($events as $event) {
            $version = $this->checks->waiverVersion($event);
            $waivers[$event->id] = $version instanceof AgreementVersion ? $version : null;
            $titles[$event->id] = $this->book->rulesOf($event)->title;
        }
        $agreementKeys = array_map(static fn (AgreementVersion $version): int => $version->agreement_id, [...array_filter($waivers), ...array_values($signedVersions)]);
        $agreements = Agreement::query()->whereKey(array_values(array_unique($agreementKeys)))->get()->keyBy('id')->all();

        $asked = [];
        foreach ($requests as $index => $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id];
            $registration = $registrations[$checkIn->event_registration_id];
            $event = $events[$registration->event_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? $waivers[$event->id] : ($signedVersions[$signature->agreement_version_id] ?? null);
            $asked[$index] = [$people[$registration->person_id], $version === null ? null : ($agreements[$version->agreement_id] ?? null)];
        }
        $parts = $this->partsOf($asked);

        $answers = [];
        foreach ($requests as $index => $request) {
            $checkIn = $checkIns[(int) $request->event_check_in_id];
            $registration = $registrations[$checkIn->event_registration_id];
            $event = $events[$registration->event_id];
            $person = $people[$registration->person_id];
            $signature = $statuses[$request->id] === SignatureRequestStatus::Signed ? ($signatures[$request->id] ?? null) : null;
            $version = $signature === null ? $waivers[$event->id] : ($signedVersions[$signature->agreement_version_id] ?? null);
            $agreement = $asked[$index][1];
            $maker = $request->made_by_person_id === null ? null : ($people[$request->made_by_person_id] ?? null);
            $answers[$request->id] = new SignatureRequestAnswer(
                $request->publicId(),
                $statuses[$request->id],
                $request->expires_at,
                $version === null || $agreement === null ? null : new SignatureRequestAgreement($agreement->key, $version->number, $agreement->name),
                $person->display_name,
                $parts[$index]['stillToSign'],
                $parts[$index]['signers'],
                new SignatureRequestEvent($event->publicId(), $titles[$event->id], $meetings[$checkIn->event_meeting_id]->starts_at),
                $secret,
                $checkIn->publicId(),
                $request->delivery,
                $maker === null ? null : PersonSummary::of($maker),
                $request->created_at,
                $request->sent_to_address === null ? null : MaskedEmail::of($request->sent_to_address),
                $request->address_typed,
                $signature?->signed_at,
                $request->made_by_integration_key_id === null ? null : ($keys[$request->made_by_integration_key_id] ?? null),
                $event,
            );
        }

        return $answers;
    }

    /**
     * The parts the agreement each of some requests asks takes for its person now, and who of them still
     * signs, read once for them all: the person first, then a parent or guardian; who still signs is empty
     * once they are current, and both are empty where the request asks no agreement.
     *
     * @param  array<int, array{0: Person, 1: ?Agreement}>  $asked  Each request's person and agreement, by the requests' places in the list.
     * @return array<int, array{signers: list<AgreementSigner>, stillToSign: list<AgreementSigner>}> By the same places.
     */
    private function partsOf(array $asked): array
    {
        $known = array_filter($asked, static fn (array $pair): bool => $pair[1] !== null);
        /** @var array<int, array{0: Person, 1: Agreement}> $known */
        $parts = $this->signatures->partsOfEach($known, $this->clock->now());

        $each = [];
        foreach (array_keys($asked) as $index) {
            $each[$index] = $parts[$index] ?? ['signers' => [], 'stillToSign' => []];
        }

        return $each;
    }
}
