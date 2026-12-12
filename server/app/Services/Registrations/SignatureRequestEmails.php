<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Registrations\SendSignatureRequestLink;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Events\EventDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\WaitingCheckIn;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Email the link (docs/design.md AGR-6, AGR-8, SEC-14, SEC-32): signature requests sent by email for a
 * person who waits to sign at a class's check-in, each a link to sign on their own phone.
 *
 * One press makes one request for each address the link goes to, under the event's lock, as a code is
 * made: for a person under 18, first one to each parent or guardian on record who has an email address;
 * then one to the address the instructor typed, or where none was typed to the address the person's own
 * messages go to, where there is one. A typed address is used for that one message, changes nothing on
 * the person's record and names nobody. An address already sent to by the same press is not sent to twice.
 *
 * Sending is limited for each person and each class, counted from the requests stored, as free seats are:
 * for one check-in, the person is sent at most {@see RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON}
 * requests, a typed address counted as theirs, and each parent or guardian on record at most as many, a
 * guardian past it left out of the press; a class is sent at most
 * {@see RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR} in an hour, this press's among
 * them. The counts are taken holding the event's row for update, as a class's seats are counted, so two
 * presses of one class are counted one after the other and cannot be raced.
 *
 * At onboarding one press makes one request for a person to sign one agreement, with no check-in: to the
 * address typed, or else to the address the person's own messages go to. Holding the person's row and the
 * maker's for update, the lower key first, the person is sent at most
 * {@see RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON} links for that agreement in 24 hours, a
 * typed address counted as theirs, and the maker sends at most
 * {@see RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR} such links in an hour.
 *
 * Until the migration that keeps whom a link went to has run, the email way is answered as not offered.
 *
 * Each request runs out with the link type's lifetime. After the commit one job for each request makes its
 * link and sends the notice, unless the request no longer stands; the job carries the request's id alone.
 */
final readonly class SignatureRequestEmails
{
    /** The window the count of a class's requests is taken over, in seconds. */
    private const int HOUR = 3_600;

    /** The window the count of a person's links for one agreement is taken over, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the requests are made in. Its default connection is asked at each call.
     * @param  SignatureRequests  $requests  The check that the person still waits, under the event's lock.
     * @param  PersonRepository  $people  The address each person's messages go to.
     * @param  GuardianshipRepository  $guardianships  The parents and guardians on record of a person under 18.
     * @param  Minors  $minors  Whether a person is under 18, as the one place that decides it says.
     * @param  SettingsReader  $settings  The limits and the link's lifetime.
     * @param  EventDays  $days  The moment now, and the organization's time of a moment.
     * @param  Dispatcher  $jobs  Pushes the jobs that send the links.
     * @param  LoggerInterface  $log  The log.
     * @param  SentToPersonColumn  $sentToPerson  Whether a request keeps whom its link went to yet.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SignatureRequests $requests,
        private PersonRepository $people,
        private GuardianshipRepository $guardianships,
        private Minors $minors,
        private SettingsReader $settings,
        private EventDays $days,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private SentToPersonColumn $sentToPerson,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Send the link for a person who waits on what their class asks to be signed, asking one document.
     *
     * @param  EventCheckIn  $checkIn  The check-in the path names.
     * @param  ActedBy  $by  The instructor or admin who pressed, or the integration key that called.
     * @param  ?string  $typed  The address the instructor typed in place of the person's own; null for none.
     * @param  ?string  $documentId  The id of the document the request asks; null for the first of what the event asks that is still to sign.
     * @return SignatureRequest|Refusal|RefusalResponse The last request made. A refusal as
     *                                                  {@see SignatureRequests::waitingUnderLock()} gives
     *                                                  one; `emailNeeded`, naming `email`, where no request
     *                                                  would be made; `overLimit` past the person's number,
     *                                                  or where every guardian left is past theirs; the
     *                                                  answer `overLimit`, with `Retry-After`, past the
     *                                                  class's number in an hour; and `unavailable` while
     *                                                  the migration that keeps whom a link went to is
     *                                                  pending.
     */
    public function send(EventCheckIn $checkIn, ActedBy $by, ?string $typed, ?string $documentId = null): SignatureRequest|Refusal|RefusalResponse
    {
        $notOffered = $this->notOffered();
        if ($notOffered !== null) {
            return $notOffered;
        }

        return $this->connections->connection()->transaction(function () use ($checkIn, $by, $typed, $documentId): SignatureRequest|Refusal|RefusalResponse {
            // The event's row for update, as a class's seats are counted under, so that two presses of one class count one after the other.
            Event::query()->whereKey($checkIn->instructedEventKey())->lockForUpdate()->firstOrFail();
            $waiting = $this->requests->waitingUnderLock($checkIn, $by, $documentId);
            if ($waiting instanceof Refusal) {
                return $waiting;
            }
            $targets = $this->targets($waiting->person, $typed);
            if ($targets === []) {
                return new Refusal(RefusalCode::EmailNeeded, "You can't send {$waiting->person->display_name} the link without an email address. Type one.", 'No request would be made: no address was typed, and neither the person nor a guardian on record has one.', ['email' => 'An email address is needed.']);
            }
            $targets = $this->withinLimits($waiting, $targets);
            if (! is_array($targets)) {
                return $targets;
            }
            $subject = $this->requests->checkInSubject($waiting);
            $now = CarbonImmutable::instance($this->days->now());
            $expiresAt = $now->addSeconds($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::SignatureRequest)));
            foreach ($targets as [$to, $address]) {
                $made = new SignatureRequest([
                    'event_check_in_id' => $waiting->checkIn->id,
                    ...$subject,
                    'delivery' => SignatureRequestDelivery::Email,
                    ...$this->keyColumns->columns($by, 'signature_requests', 'made'),
                    'secret_fingerprint' => null,
                    'sent_to_address' => $address,
                    'address_typed' => $to === null,
                    'sent_to_person_id' => $to?->id,
                    'expires_at' => $expiresAt,
                ]);
                $made->save();
                $this->jobs->dispatch(new SendSignatureRequestLink($made->public_id));
                $this->log->info('A signature request was sent by email', ['signatureRequestId' => $made->public_id, 'eventCheckInId' => $waiting->checkIn->public_id, 'eventId' => $waiting->event->public_id]);
            }

            return $made;
        });
    }

    /**
     * Send the link for a person to sign an agreement at onboarding.
     *
     * @param  Person  $person  The person the path names.
     * @param  Document  $agreement  The agreement to sign.
     * @param  ActedBy  $by  The admin who pressed, or the integration key that called.
     * @param  ?string  $typed  The address typed in place of the person's own; null for none.
     * @return SignatureRequest|Refusal|RefusalResponse The request made. A refusal as
     *                                                  {@see SignatureRequests::personUnderLock()} gives
     *                                                  one; `emailNeeded`, naming `email`, where the person
     *                                                  has no address and none was typed; `overLimit` past
     *                                                  the person's number for the agreement in 24 hours;
     *                                                  the answer `overLimit`, with `Retry-After`, past the
     *                                                  maker's number in an hour; and `unavailable` while
     *                                                  the migration that keeps whom a link went to is
     *                                                  pending.
     */
    public function sendToPerson(Person $person, Document $agreement, ActedBy $by, ?string $typed): SignatureRequest|Refusal|RefusalResponse
    {
        $notOffered = $this->notOffered();
        if ($notOffered !== null) {
            return $notOffered;
        }

        return $this->connections->connection()->transaction(function () use ($person, $agreement, $by, $typed): SignatureRequest|Refusal|RefusalResponse {
            // The person's row and the maker's for update, the lower key first, so that both counts are taken one press after the other.
            $refused = $this->requests->personUnderLock($person, $agreement, $by);
            if ($refused !== null) {
                return $refused;
            }
            $address = $typed ?? $this->people->getEmail($person)?->value;
            if ($address === null) {
                return new Refusal(RefusalCode::EmailNeeded, "You can't send {$person->display_name} the link without an email address. Type one.", 'No address was typed, and the person has none.', ['email' => 'An email address is needed.']);
            }
            $over = $this->personOverLimit($person, $agreement, $by);
            if ($over !== null) {
                return $over;
            }
            $made = new SignatureRequest([
                'event_check_in_id' => null,
                'person_id' => $person->id,
                'document_id' => $agreement->id,
                'delivery' => SignatureRequestDelivery::Email,
                ...$this->keyColumns->columns($by, 'signature_requests', 'made'),
                'secret_fingerprint' => null,
                'sent_to_address' => $address,
                'address_typed' => $typed !== null,
                'sent_to_person_id' => $typed === null ? $person->id : null,
                'expires_at' => CarbonImmutable::instance($this->days->now())->addSeconds($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::SignatureRequest))),
            ]);
            $made->save();
            $this->jobs->dispatch(new SendSignatureRequestLink($made->public_id));
            $this->log->info('A signature request was sent by email for a person', ['signatureRequestId' => $made->public_id, 'personId' => $person->public_id, 'agreementId' => $agreement->public_id]);

            return $made;
        });
    }

    /**
     * Whether a press at onboarding passes a limit, counted from the requests stored while the person's row
     * and the maker's are held for update: the person's links for the agreement in the last 24 hours, with
     * this one, past the person's number; or the maker's links for people in the last hour, with this one,
     * past the maker's number. Null within both.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  ActedBy  $by  The maker: an admin, or an integration key.
     * @return Refusal|RefusalResponse|null The refusal `overLimit`, the maker's with `Retry-After`.
     */
    private function personOverLimit(Person $person, Document $agreement, ActedBy $by): Refusal|RefusalResponse|null
    {
        $now = CarbonImmutable::instance($this->days->now());
        $over = StandardRefusals::overLimit();
        $ofPeople = SignatureRequest::query()->whereNull('event_check_in_id')->where('delivery', SignatureRequestDelivery::Email->value);
        $perPerson = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON));
        $sent = (clone $ofPeople)->where('person_id', $person->id)->where('document_id', $agreement->id)->where('created_at', '>', $now->subSeconds(self::DAY))->count();
        if ($sent + 1 > $perPerson) {
            return new Refusal($over->code, "You can't send {$person->display_name} the link again today. Show them the code instead.", 'The person was sent the most signature requests by email for the agreement in 24 hours (signatureRequestEmailsPerPerson).');
        }
        $perMaker = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR));
        $inTheHour = (clone $ofPeople)->where($by->key === null ? 'made_by_person_id' : 'made_by_integration_key_id', $by->key === null ? $by->person?->id : $by->key->id)->where('created_at', '>', $now->subSeconds(self::HOUR))->orderBy('created_at')
            ->get(['created_at'])->map(static fn (SignatureRequest $request): CarbonImmutable => $request->created_at)->all();
        if (count($inTheHour) + 1 <= $perMaker) {
            return null;
        }
        // Room is made as the oldest of the hour's links age out of it: as many as this press passes the limit by.
        $oldest = $inTheHour[min(count($inTheHour) + 1 - $perMaker, count($inTheHour)) - 1] ?? null;
        $until = $oldest === null ? $now->addSeconds(self::HOUR) : $oldest->addSeconds(self::HOUR);
        $time = $this->days->local($until)->format('g:i a');

        return new RefusalResponse(
            new Refusal($over->code, "You can't send more links until {$time}. Show the code instead.", 'The admin sent the most signature requests by email for people in an hour (signatureRequestEmailsPerMakerPerHour). Retry-After gives the seconds to wait.'),
            ['Retry-After' => (string) max(1, (int) ceil($until->getTimestamp() - $now->getTimestamp()))],
        );
    }

    /**
     * The refusal of the email way while it is not offered: `unavailable`, as for a type of link the server
     * does not send, until the migration that keeps whom a link went to has run; null once it is offered.
     */
    public function notOffered(): ?Refusal
    {
        return $this->sentToPerson->isThere() ? null : new Refusal(RefusalCode::Unavailable, 'Links of this type cannot be sent yet.', 'The email way is not offered until the migration that keeps whom a link went to has run.');
    }

    /**
     * Whom one press sends the link to, in order: for a person under 18 each parent or guardian on record
     * with an address, then the typed address, or else the person's own; no address twice.
     *
     * @param  Person  $person  The person who waits.
     * @param  ?string  $typed  The address typed; null for none.
     * @return list<array{0: ?Person, 1: string}> The person each goes to, null for a typed address, and the address.
     */
    private function targets(Person $person, ?string $typed): array
    {
        $targets = [];
        if ($this->minors->isUnder18($person)) {
            foreach ($this->guardianships->getGuardians($person) as $guardian) {
                $address = $this->people->getEmail($guardian)?->value;
                if ($address !== null) {
                    $targets[] = [$guardian, $address];
                }
            }
        }
        if ($typed !== null) {
            $targets[] = [null, $typed];
        } else {
            $own = $this->people->getEmail($person)?->value;
            if ($own !== null) {
                $targets[] = [$person, $own];
            }
        }
        $seen = [];
        $once = [];
        foreach ($targets as $target) {
            $key = mb_strtolower(trim($target[1]));
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $once[] = $target;
            }
        }

        return $once;
    }

    /**
     * Whom this press sends to within the limits, counted from the requests stored while the event's row is
     * held for update: the requests of this check-in to the person or a typed address, with this press's,
     * past the person's number refuse the press; a guardian sent their number for this check-in already is
     * left out of it, and the press is refused where nobody is left; and the class's requests of the last
     * hour, with this press's, past the class's number refuse it.
     *
     * @param  WaitingCheckIn  $waiting  The check-in, locked.
     * @param  list<array{0: ?Person, 1: string}>  $targets  Whom this press would send to.
     * @return non-empty-list<array{0: ?Person, 1: string}>|Refusal|RefusalResponse Whom it sends to; or the refusal `overLimit`.
     */
    private function withinLimits(WaitingCheckIn $waiting, array $targets): array|Refusal|RefusalResponse
    {
        $personKey = $waiting->person->id;
        $ofCheckIn = SignatureRequest::query()->where('event_check_in_id', $waiting->checkIn->id)->where('delivery', SignatureRequestDelivery::Email->value);
        $perPerson = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON));
        $personOver = self::personOverRefusal($waiting->person->display_name);
        $notToGuardian = count(array_filter($targets, static fn (array $target): bool => $target[0] === null || $target[0]->id === $personKey));
        $sent = (clone $ofCheckIn)->where(static fn (Builder $query): Builder => $query->whereNull('sent_to_person_id')->orWhere('sent_to_person_id', $personKey))->count();
        if ($notToGuardian > 0 && $sent + $notToGuardian > $perPerson) {
            return $personOver;
        }
        $guardianKeys = [];
        foreach ($targets as [$to]) {
            if ($to !== null && $to->id !== $personKey) {
                $guardianKeys[] = $to->id;
            }
        }
        $sentToGuardian = [];
        if ($guardianKeys !== []) {
            foreach ((clone $ofCheckIn)->whereIn('sent_to_person_id', $guardianKeys)->selectRaw('sent_to_person_id, count(*) as sent')->groupBy('sent_to_person_id')->toBase()->get() as $row) {
                $sentToGuardian[(int) $row->sent_to_person_id] = (int) $row->sent;
            }
        }
        $targets = array_values(array_filter($targets, static fn (array $target): bool => $target[0] === null || $target[0]->id === $personKey || ($sentToGuardian[$target[0]->id] ?? 0) < $perPerson));
        if ($targets === []) {
            return $personOver;
        }
        $now = CarbonImmutable::instance($this->days->now());
        $inTheHour = SignatureRequest::query()
            ->whereIn('event_check_in_id', EventCheckIn::query()->whereIn('event_registration_id', Registration::query()->where('event_id', $waiting->event->id)->select('id'))->select('id'))
            ->where('delivery', SignatureRequestDelivery::Email->value)
            ->where('created_at', '>', $now->subSeconds(self::HOUR))
            ->orderBy('created_at')
            ->get(['created_at'])
            ->map(static fn (SignatureRequest $request): CarbonImmutable => $request->created_at)
            ->all();
        $perEvent = max(1, $this->settings->integer(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR));
        if (count($inTheHour) + count($targets) <= $perEvent) {
            return $targets;
        }
        // Room is made as the oldest of the hour's requests age out of it: as many as this press passes the limit by.
        $freed = count($inTheHour) + count($targets) - $perEvent;
        $oldest = $inTheHour[min($freed, count($inTheHour)) - 1] ?? null;
        $until = $oldest === null ? $now->addSeconds(self::HOUR) : $oldest->addSeconds(self::HOUR);

        return self::classOverRefusal($this->days->local($until), max(1, (int) ceil($until->getTimestamp() - $now->getTimestamp())));
    }

    /**
     * The refusal of a link to sign sent by email once the person of a check-in was sent their number of them:
     * the one sentence, which the practice class answers too (docs/design.md EVT-48).
     *
     * @param  string  $name  The person's name, as the roster gives it.
     */
    public static function personOverRefusal(string $name): Refusal
    {
        return new Refusal(StandardRefusals::overLimit()->code, "You can't send {$name} the link again. Show them the code instead.", 'The person was sent the most signature requests by email (signatureRequestEmailsPerPerson).');
    }

    /**
     * The refusal of a link to sign sent by email once the class was sent its number of them in an hour, with the
     * seconds to wait: the one sentence, which the practice class answers too (docs/design.md EVT-48).
     *
     * @param  \DateTimeImmutable  $until  When a link may be sent again, where the organization is.
     * @param  int  $seconds  How long until then, at least one.
     */
    public static function classOverRefusal(\DateTimeImmutable $until, int $seconds): RefusalResponse
    {
        return new RefusalResponse(
            new Refusal(StandardRefusals::overLimit()->code, "You can't send more links for this class until {$until->format('g:i a')}. Show them the code instead.", 'The class was sent the most signature requests by email in an hour (signatureRequestEmailsPerEventPerHour). Retry-After gives the seconds to wait.'),
            ['Retry-After' => (string) $seconds],
        );
    }
}
