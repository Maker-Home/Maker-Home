<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\Guardianships;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventPlaceType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Http\Resources\Documents\DocumentSummary;
use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Documents\AttachedDocumentAnswers;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\Wording;
use App\Support\System\SystemSettings;

/**
 * The notices of registrations for events (docs/design.md MSG-2, EVT-3, EVT-29): a registration
 * confirmed, which says when and where, and for an online event carries its link, which nobody but the
 * people registered and the admins is given; and a registration canceled because its payment did not go
 * through; and a registration that rested on an earlier class whose attendance was submitted without its
 * person's completion, which says that it needs the certification by the time its class starts (CERT-5).
 * Each goes to the person registered, or to the guardian who registered them, but the last, which goes
 * to the person it is about and, while they are under 18, to each of their guardians of today, as a notice
 * about a person turning an age goes, never to whoever made the registration because they made it. Each is sent by a
 * job the part pushes in the transaction that caused it, so a change rolled back tells nobody, and checks
 * when it is sent that its reason still holds. Neither may be switched off, as each is about the person's
 * own registration (NTF-3). The notifier sends nothing twice for one cause.
 *
 * The confirmation names, one line each with a link to its page, the documents the class's course carries
 * that the person registered reads (CNT-7), and nothing where it carries none.
 *
 * The confirmation of a seat priced as a nonmember's carries its class pass (EVT-33), issued in the worker
 * that sends it, as a secret value: a send tried again issues one more, and the one sent before keeps
 * working. The confirmation of a registration an admin made carries the link to the button that proves
 * the address it went to, as a purchase's confirmation does (EVT-4, EVT-34), made in the worker too. A
 * wording that leaves either out still carries it, at its end.
 */
final readonly class RegistrationNotices
{
    /** A registration confirmed. */
    public const string REGISTERED = 'events.registered';

    /** A registration canceled because its payment did not go through. */
    public const string NOT_PAID = 'events.registrationNotPaid';

    /** The event of a registration moved by the organization after it was published. */
    public const string CHANGED = 'events.registrationChanged';

    /** A registration canceled because the organization canceled its event. */
    public const string CANCELED = 'events.registrationCanceled';

    /**
     * A registration that rested on an earlier class whose attendance was submitted without its person's
     * completion, so it needs the certification by the time its class starts (CERT-5). Its cause is the
     * earlier registration's public id.
     */
    public const string NOT_EARNED = 'events.certificationNotEarned';

    /** The parameter that names, one line each, the documents a class's course carries that the person registered reads. */
    public const string DOCUMENTS = 'documents';

    /** The path of a document's page on the frontend, before its id. */
    private const string DOCUMENT_PAGE_PATH = '/portal/documents/';

    /** The parameter of the sentence that carries the link to the button that proves the address. */
    public const string CONFIRM = 'confirm';

    /** The sentence before that link. */
    public const string CONFIRM_WORDS = 'To show this address is yours, open this link and press the button there:';

    /**
     * The sentence of a move's notice to a person whose cancel now gives back everything until the start
     * (EVT-8): one who was in the event when it moved. A person who registered after the move is told the
     * new time and nothing of a refund, and so is one whose registration cost nothing.
     */
    public const string FULL_REFUND_WORDS = 'If that no longer suits, the registration can be canceled for a full refund until it starts.';

    /** Every key, in the catalogue's order. */
    private const array KEYS = [self::REGISTERED, self::NOT_PAID, self::CHANGED, self::CANCELED, self::NOT_EARNED];

    /** The made-up values a preview and a test send are filled with. */
    private const array SAMPLES = ['pass' => ClassPassSentences::SAMPLE, 'confirm' => self::CONFIRM_WORDS.' https://members.example.org'.RegistrationLinks::CONFIRM_ADDRESS_PATH.'?secret=sample', 'name' => 'Sample Person', 'organization' => 'Organization name', 'event' => 'Sample class', 'person' => 'Sample Person', 'when' => 'Saturday 4 May at 6:00 pm', 'where' => 'Room one', 'reason' => 'The instructor is ill', 'refund' => 'Everything paid for it, $25.00, is being refunded to the card it was paid with.', 'fullRefund' => self::FULL_REFUND_WORDS, 'earlier' => 'Wood shop safety', 'earlierDay' => 'Saturday 27 April', 'certification' => 'Wood shop safety', 'documents' => 'Laser safety rules: https://members.example.org/portal/documents/h4Tq9ZsLw2RxK7nVb5McJp'];

    /**
     * @param  Notifier  $notifier  Sends them.
     * @param  RegistrationReader  $reader  The registration as it stands when the notice is sent.
     * @param  EventBook  $events  Its event's meetings.
     * @param  AreaBook  $areas  Its event's area.
     * @param  EventDays  $days  The organization's time of a meeting.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  Registrations  $registrations  The refund a cancel ordered.
     * @param  ClassPassSentences  $passes  The class pass a confirmation of a seat priced as a nonmember's carries.
     * @param  RegistrationLinks  $links  The link to the button a confirmation of an admin's registration carries.
     * @param  CertificationsOnTheWay  $onItsWay  The certifications a registration still needs that an earlier class did not give.
     * @param  Guardianships  $guardianships  The guardians of today of a person under 18.
     * @param  RegistrationTermsReader  $terms  Whether a cancel of a registration now gives back everything until its event starts.
     * @param  RefundsNotMade  $refundsNotMade  What of a registration canceled with its event could not be refunded, and why.
     * @param  AttachedDocumentAnswers  $documents  The documents a class's course carries that the person registered reads.
     */
    public function __construct(
        private Notifier $notifier,
        private RegistrationReader $reader,
        private EventBook $events,
        private AreaBook $areas,
        private EventDays $days,
        private SettingsReader $settings,
        private Registrations $registrations,
        private ClassPassSentences $passes,
        private RegistrationLinks $links,
        private CertificationsOnTheWay $onItsWay,
        private Guardianships $guardianships,
        private RegistrationTermsReader $terms,
        private RefundsNotMade $refundsNotMade,
        private AttachedDocumentAnswers $documents,
    ) {}

    /**
     * The five, as the catalogue of notifications holds them.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::REGISTERED, 'You are registered for {event}',
                "Hello {name}. The registration of {person} for {event} with {organization} is confirmed. It starts {when}, at {where}. {pass} {confirm}\n\n{documents}", [ClassPassSentences::PARAMETER, self::CONFIRM]),
            self::entry(self::NOT_PAID, 'Your registration for {event} was canceled',
                'Hello {name}. The payment for the registration of {person} for {event} with {organization} did not go through, so the registration was canceled and its seat released. Check your saved card, then register again if seats are left.'),
            self::entry(self::CHANGED, '{event} has moved',
                'Hello {name}. {event} with {organization}, which {person} is registered for, has moved. The reason given: {reason}. It now starts {when}, at {where}. {fullRefund}'),
            self::entry(self::CANCELED, '{event} was canceled',
                'Hello {name}. {event} with {organization} was canceled. The reason given: {reason}. The registration of {person} is canceled. {refund}'),
            self::entry(self::NOT_EARNED, '{event} needs {certification}',
                'Hello {name}. The attendance of {earlier} with {organization}, on {earlierDay}, was submitted, and {person} did not complete it. The registration of {person} for {event}, which starts {when}, needs {certification} by the time it starts.'),
        ];
    }

    /**
     * Send one notice about a registration, where its reason still holds.
     *
     * @param  string  $key  One of the five keys.
     * @param  string  $registrationId  The registration's public id.
     * @param  ?string  $cause  What caused it, where one registration can be told of it more than once; null otherwise.
     * @return bool Whether it was handed to the notifier: false for a registration gone, and one that no
     *              longer stands as the notice says.
     *
     * @throws \LogicException For a key that is not one of the five.
     */
    public function send(string $key, string $registrationId, ?string $cause = null): bool
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new \LogicException("The registrations send no notice {$key}.");
        }
        $registration = $this->reader->find($registrationId);
        $earlier = $key === self::NOT_EARNED && $cause !== null ? $this->reader->find($cause) : null;
        $missed = $registration !== null && $earlier !== null ? $this->onItsWay->missedBy($registration, $earlier) : [];
        $holds = $registration !== null && match ($key) {
            self::REGISTERED => $registration->canceled_at === null && $registration->confirmed_at !== null,
            self::CHANGED => $registration->canceled_at === null,
            self::NOT_EARNED => $missed !== [],
            default => $registration->canceled_at !== null,
        };
        if ($registration === null || ! $holds) {
            return false;
        }
        $event = Event::query()->whereKey($registration->event_id)->firstOrFail();
        $person = Person::query()->whereKey($registration->person_id)->first();
        if ($person === null) {
            return false;
        }
        $to = $registration->reason === null && $registration->registered_by_person_id !== $registration->person_id
            ? Person::query()->whereKey($registration->registered_by_person_id)->first() ?? $person
            : $person;
        $told = $key === self::NOT_EARNED ? [$person, ...$this->guardianships->guardiansOf($person)] : [$to];
        $parameters = $this->eventFacts($event);
        if ($key === self::CHANGED || $key === self::CANCELED) {
            $parameters['reason'] = rtrim((string) ($key === self::CANCELED ? $event->cancel_reason : $event->move_reason), '.');
        }
        if ($key === self::CANCELED) {
            $parameters['refund'] = $this->refundWords($registration, $cause);
        }
        if ($key === self::REGISTERED) {
            $parameters[self::DOCUMENTS] = $this->documentLines($event, $person);
        }
        if ($key === self::CHANGED) {
            // A registration that cost nothing is told nothing of a refund.
            $parameters['fullRefund'] = $this->reader->linesOf($registration) !== [] && $this->terms->of([$registration], [$event->id => $event], $this->events->meetingsOf([$event]))[$registration->id]->everythingUntilStart() ? self::FULL_REFUND_WORDS : '';
        }
        if ($earlier !== null && $missed !== []) {
            $earlierEvent = Event::query()->whereKey($earlier->event_id)->firstOrFail();
            $earlierFirst = ($this->events->meetingsOf([$earlierEvent])[$earlierEvent->id] ?? [])[0] ?? null;
            $parameters['earlier'] = $this->events->rulesOf($earlierEvent)->title;
            $parameters['earlierDay'] = $earlierFirst === null ? 'a day still to be set' : $this->days->local($earlierFirst->starts_at)->format('l j F');
            $parameters['certification'] = self::listed(array_map(static fn (Certification $certification): string => $certification->name, $missed));
        }
        $secrets = $key === self::REGISTERED ? [ClassPassSentences::PARAMETER => $this->passes->issued([$registration]), self::CONFIRM => $this->confirmWords($registration)] : [];
        foreach ($told as $each) {
            $named = ['name' => $each->display_name, 'person' => $each->id === $person->id ? 'you' : $person->display_name, ...$parameters];
            $this->notifier->send($key, new NotificationTarget(Recipient::person($each), $named, $secrets), $key.'.'.$registration->public_id.($cause === null ? '' : '.'.$cause));
        }

        return true;
    }

    /**
     * The facts of an event a notice about it says: the organization, the event's title, when its first
     * meeting starts and where it is, in words.
     *
     * @param  Event  $event  The event.
     * @return array{organization: string, event: string, when: string, where: string}
     */
    public function eventFacts(Event $event): array
    {
        $first = ($this->events->meetingsOf([$event])[$event->id] ?? [])[0] ?? null;

        return [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'event' => $this->events->rulesOf($event)->title,
            'when' => $first === null ? 'at a time still to be set' : $this->days->local($first->starts_at)->format('l j F \a\t g:i a'),
            'where' => $this->where($event),
        ];
    }

    /**
     * The documents a class's course carries that the person registered reads, one line each, "{title}: {link}",
     * the link the document's page on the frontend (CNT-7); empty for a general event, and where there are none.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person registered.
     */
    private function documentLines(Event $event, Person $person): string
    {
        if ($event->course_id === null) {
            return '';
        }
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');

        return implode("\n", array_map(static fn (DocumentSummary $document): string => $document->title.': '.$frontend.self::DOCUMENT_PAGE_PATH.$document->id->value, $this->documents->ofCourseFor($event->course_id, $person)));
    }

    /**
     * Names as a sentence lists them: one, two joined by "and", or more with commas.
     *
     * @param  non-empty-list<string>  $names  The names.
     */
    private static function listed(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    /**
     * The sentence with the link to the button that proves the address, for a registration an admin made
     * whose address is not proven yet; empty for any other, and where no link can be made.
     *
     * @param  Registration  $registration  The registration.
     */
    private function confirmWords(Registration $registration): string
    {
        $link = $registration->reason === null || $registration->purchase_id !== null || $registration->address_confirmed_at !== null ? null : $this->links->confirmAddressLink($registration);

        return $link === null ? '' : self::CONFIRM_WORDS.' '.$link;
    }

    /**
     * What the cancels of a registration give back in all, as one sentence; or, for one its person had
     * canceled before the event was, what the event's cancel gave back now, as the rest of what was paid
     * where something went back before it (EVT-8). Where what was paid could not be refunded to the card,
     * or not all of it, it says what the treasurer will refund, and why: a dispute open, a payment made
     * outside this site, or a refund the payment company could not make.
     *
     * @param  Registration  $registration  The registration.
     * @param  ?string  $cause  The public id of the refund the event's cancel gave a registration canceled before it; null otherwise.
     */
    private function refundWords(Registration $registration, ?string $cause): string
    {
        $refund = $this->registrations->givenBackOf($registration);
        $now = $cause === null ? null : RefundOrder::query()->where('public_id', $cause)->first();
        if ($now instanceof RefundOrder) {
            $amount = new Money($now->amount, $now->currency);

            return $refund !== null && $refund->amount > $now->amount
                ? 'It was canceled already, and the rest of what was paid for it, '.LedgerAmounts::words($amount).', is being refunded to the card it was paid with.'
                : 'It was canceled already, and what was paid for it, '.LedgerAmounts::words($amount).', is being refunded to the card it was paid with.';
        }

        $owing = $this->refundsNotMade->owing($registration);
        if ($owing !== null) {
            $owed = LedgerAmounts::words($owing['owed']);

            return match (true) {
                $refund !== null => LedgerAmounts::words($refund).' of what was paid for it is being refunded to the card it was paid with. The rest, '.$owed.', could not be refunded yet. The treasurer has been told and will refund it.',
                $owing['disputed'] => 'What was paid for it, '.$owed.', is disputed with the bank of the card it was paid with. It comes back through the dispute, or the treasurer refunds it once the dispute is closed.',
                $owing['paidOutside'] => 'What was paid for it, '.$owed.', was not paid online, so the treasurer will refund it to you.',
                default => 'What was paid for it, '.$owed.', could not be refunded to the card it was paid with yet. The treasurer has been told and will refund it.',
            };
        }

        return $refund === null
            ? 'Nothing was paid for it, so there is nothing to refund.'
            : 'What was paid for it, '.LedgerAmounts::words($refund).', is being refunded to the card it was paid with.';
    }

    /**
     * Where an event is, in words: its area's name, an online event's link, or the words of a place
     * elsewhere.
     *
     * @param  Event  $event  The event.
     */
    private function where(Event $event): string
    {
        return match ($event->place_type) {
            EventPlaceType::Area => $event->area_id === null ? 'a place still to be set' : ($this->areas->byKeys([$event->area_id])[$event->area_id]->name ?? 'a place still to be set'),
            EventPlaceType::Online => $event->online_link === null ? 'online, by a link still to be sent' : 'online, at '.$event->online_link,
            EventPlaceType::Elsewhere => $event->place_words ?? 'a place still to be set',
            null => 'a place still to be set',
        };
    }

    /**
     * One notice to the person registered or their guardian, by email or a direct chat message.
     *
     * @param  string  $key  Its key.
     * @param  string  $subject  Its email's subject.
     * @param  string  $body  Its words.
     * @param  list<string>  $secret  The parameters that are secret, each carried by a wording that leaves it out.
     */
    private static function entry(string $key, string $subject, string $body, array $secret = []): NotificationEntry
    {
        $named = [];
        preg_match_all('/\{([a-zA-Z]+)\}/', $subject.' '.$body, $named);

        return new NotificationEntry(
            key: $key,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: array_intersect_key(self::SAMPLES, array_flip($named[1])),
            secretParameters: $secret,
            typedParameters: ['name' => 'there', 'person' => 'the person you registered'],
            alwaysCarried: $secret,
        );
    }
}
