<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonAges;
use App\Enums\Registrations\SignatureRequestSigner;
use App\Http\Resources\Registrations\SignatureRequest as SignatureRequestAnswer;
use App\Http\Resources\Registrations\SignatureRequestAgreement;
use App\Http\Resources\Registrations\SignatureRequestEvent;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Events\EventBook;
use App\Support\People\MaskedEmail;

/**
 * The answers of signature requests (docs/design.md AGR-6), for one or a page in a fixed number of
 * statements for each event: where each stands, the agreement it asks, whom it is for and who signs, and
 * the class, with the fields the roster's readers are given beside them.
 */
final readonly class SignatureRequestAnswers
{
    /** The age from which a person signs for themselves. */
    private const int ADULT_AGE = 18;

    /**
     * @param  SignatureRequests  $requests  Where each stands, and the signatures given through them.
     * @param  RegistrationChecks  $checks  The waiver an event asks now.
     * @param  EventBook  $book  An event's title as it stands.
     * @param  PersonAges  $ages  Whether the person is under 18.
     */
    public function __construct(
        private SignatureRequests $requests,
        private RegistrationChecks $checks,
        private EventBook $book,
        private PersonAges $ages,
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
        $checkIns = EventCheckIn::query()->whereKey(array_values(array_unique(array_map(static fn (SignatureRequest $request): int => $request->event_check_in_id, $requests))))->get()->keyBy('id')->all();
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_registration_id, $checkIns))))->get()->keyBy('id')->all();
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id')->all();
        $meetings = EventMeeting::query()->whereKey(array_values(array_unique(array_map(static fn (EventCheckIn $checkIn): int => $checkIn->event_meeting_id, $checkIns))))->get()->keyBy('id')->all();
        $personKeys = [...array_map(static fn (Registration $registration): int => $registration->person_id, $registrations), ...array_map(static fn (SignatureRequest $request): int => $request->made_by_person_id, $requests)];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $signedVersions = AgreementVersion::query()->whereKey(array_values(array_unique(array_map(static fn (object $signature): int => $signature->agreement_version_id, $signatures))))->get(['id', 'agreement_id', 'number'])->keyBy('id')->all();
        $waivers = [];
        $titles = [];
        foreach ($events as $event) {
            $version = $this->checks->waiverVersion($event);
            $waivers[$event->id] = $version instanceof AgreementVersion ? $version : null;
            $titles[$event->id] = $this->book->rulesOf($event)->title;
        }
        $agreementKeys = array_map(static fn (AgreementVersion $version): int => $version->agreement_id, [...array_filter($waivers), ...array_values($signedVersions)]);
        $agreements = Agreement::query()->whereKey(array_values(array_unique($agreementKeys)))->get()->keyBy('id')->all();

        $answers = [];
        foreach ($requests as $request) {
            $checkIn = $checkIns[$request->event_check_in_id];
            $registration = $registrations[$checkIn->event_registration_id];
            $event = $events[$registration->event_id];
            $person = $people[$registration->person_id];
            $signature = $signatures[$request->id] ?? null;
            $version = $signature === null ? $waivers[$event->id] : ($signedVersions[$signature->agreement_version_id] ?? null);
            $agreement = $version === null ? null : ($agreements[$version->agreement_id] ?? null);
            $maker = $people[$request->made_by_person_id] ?? null;
            $age = $this->ages->age($person);
            $answers[] = new SignatureRequestAnswer(
                $request->publicId(),
                $statuses[$request->id],
                $request->expires_at,
                $version === null || $agreement === null ? null : new SignatureRequestAgreement($agreement->key, $version->number, $agreement->name),
                $person->display_name,
                $age !== null && $age < self::ADULT_AGE ? SignatureRequestSigner::Guardian : SignatureRequestSigner::Person,
                new SignatureRequestEvent($event->publicId(), $titles[$event->id], $meetings[$checkIn->event_meeting_id]->starts_at),
                $secret,
                $checkIn->publicId(),
                $request->delivery,
                $maker === null ? null : PersonSummary::of($maker),
                $request->created_at,
                $request->sent_to_address === null ? null : MaskedEmail::of($request->sent_to_address),
                $request->address_typed,
                $signature?->signed_at,
                $event,
            );
        }

        return $answers;
    }
}
