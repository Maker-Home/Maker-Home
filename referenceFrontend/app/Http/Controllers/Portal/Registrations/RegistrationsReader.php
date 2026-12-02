<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiPool;
use App\ApiClient\Attendance;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarEventList;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CurrentToken;
use App\ApiClient\DocumentSummary;
use App\ApiClient\EventLink;
use App\ApiClient\EventPlaceType;
use App\ApiClient\HeldUpRegistration;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationRestsOn;
use App\ApiClient\RegistrationSort;
use App\ApiClient\RegistrationState;
use App\Contracts\PooledReader;
use App\Http\Controllers\Public\Events\MemberSides;
use App\Http\Controllers\Public\Events\TermsWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarPageEvents;
use App\Services\Events\EventToSign;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\MoneyWords;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\OptionChangeWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * What the person signed in is registered for (docs/design.md POR-8, EVT-7), as the server answers it,
 * for their page of registrations and the card "Yours" on their home:
 *
 * - **Coming up:** the events the server lists as theirs (`listEvents` with `mine`) that are not over,
 *   from today through the longest span the server lists at once, each with when and where, how the
 *   registration stands and whether it may be canceled now from `yours`, and what canceling now gives
 *   back, from the event's terms, what the registration rests on and what rests on it, and the
 *   documents its class's course carries, as the event's `documents` give them, and what of them is
 *   still theirs to sign, as `yours.toSign` names it, and the Store items it lists, as the event's `itemIds`
 *   give them (EVT-45). The card "Yours" takes the next of them from the
 *   calendar the home already read, where that holds them for sure.
 * - **Every registration:** their registrations as the server lists them (`listPersonEventRegistrations`),
 *   canceled ones included, a page at a time, each with the documents its class's course carries, as
 *   the registration's `documents` give them, and the Store items its event lists, as its `itemIds` give them; and, the same way, a child's, for their guardian's page of
 *   them ({@see ShowChildRegistrations}).
 *
 * Nothing is counted or decided here: a state is the server's, and what canceling gives back is said
 * from the terms the server states.
 *
 * On the home, the card asks for its own list with the page's other reads ({@see self::ask()}) where the
 * calendar's address already says it cannot hold the person's next events; where it could and holds
 * fewer, the list is read in turn as the card is drawn. It is bound for the request, so the card reads
 * the call the home asked.
 */
final class RegistrationsReader implements PooledReader
{
    /** The most days the server lists events for at once. */
    public const int DAYS = 92;

    /** The most events read for one span. */
    public const int MOST = 200;

    /** How many registrations a page of every registration holds. */
    public const int PAGE = 20;

    /** @var ?PendingCall<CalendarEventList> The person's events coming up, asked with the page's other reads; null where they were not. */
    private ?PendingCall $coming = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  Each event's page.
     * @param  EventToSign  $toSign  What of each is still the person's to sign, with the page that signs it.
     * @param  CalendarPageEvents  $calendar  The events the calendar of the same page read.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly PortalPerson $person,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
        private readonly EventToSign $toSign,
        private readonly CalendarPageEvents $calendar,
    ) {}

    /**
     * Ask, once, for the person's events coming up, for the card "Yours", where what the calendar of the
     * same page asked cannot hold them ({@see CalendarPageEvents::mayHoldOwnFrom()}). The page asks its
     * calendar first.
     */
    #[\Override]
    public function ask(): void
    {
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
        if ($this->coming === null && ! $this->calendar->mayHoldOwnFrom($today)) {
            $this->coming = $this->pool->listEvents(...self::comingAsked($today));
        }
    }

    /**
     * The events coming up that the person is registered for, the soonest first.
     *
     * Each carries what the registration rests on and the later registrations that rest on it
     * (docs/design.md CERT-5), as `yours` answers them, the documents its course carries that the
     * server gives the person (CNT-7), what of them is still theirs to sign (`yours.toSign`), and
     * whether the class has started, as the event's `started` says it.
     *
     * Each carries its registration's version tag as `yours` gives it, which Cancel sends back, with no
     * read of its own.
     *
     * @return list<array{registrationId: string, registrationTag: string, eventId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, heldUp: list<HeldUpRegistration>, documents: list<DocumentSummary>, links: list<EventLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>|ShownRefusal
     */
    public function coming(): array|ShownRefusal
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $answer = $this->comingRead($now);

        return $answer instanceof ShownRefusal ? $answer : $this->rows($answer, $now);
    }

    /**
     * The next events coming up that the person is registered for, the soonest first, as {@see coming()}
     * gives them first: for the card "Yours" on their home. Where the calendar of the same page already
     * read them for sure ({@see CalendarPageEvents::ownFrom()}), they are taken from it, and the server is
     * asked nothing more.
     *
     * @param  int  $count  How many.
     * @return list<array{registrationId: string, registrationTag: string, eventId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, heldUp: list<HeldUpRegistration>, documents: list<DocumentSummary>, links: list<EventLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>|ShownRefusal
     */
    public function next(int $count): array|ShownRefusal
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $answer = $this->calendar->ownFrom($now->setTimezone($this->organization->zone()), $count) ?? $this->comingRead($now);

        return $answer instanceof ShownRefusal ? $answer : array_slice($this->rows($answer, $now), 0, $count);
    }

    /**
     * The events the server lists as the person's from today through the longest span it lists at once,
     * those not over: from the call asked with the page's other reads where there is one, else read now.
     *
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<CalendarEvent>|ShownRefusal
     */
    private function comingRead(\DateTimeImmutable $now): array|ShownRefusal
    {
        $answer = $this->coming !== null ? $this->coming->answer() : $this->pool->listEvents(...self::comingAsked($now->setTimezone($this->organization->zone())))->answer();

        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, 'listEvents') : $answer->items;
    }

    /**
     * What listEvents is asked for the person's events coming up, by the operation's names for its fields.
     *
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone.
     * @return array{from: string, until: string, coming: bool, mine: bool, limit: int}
     */
    private static function comingAsked(\DateTimeImmutable $today): array
    {
        return ['from' => $today->format('Y-m-d'), 'until' => $today->modify('+'.self::DAYS.' days')->format('Y-m-d'), 'coming' => true, 'mine' => true, 'limit' => self::MOST];
    }

    /**
     * The events the person is registered for, each as a line of what is coming up draws it.
     *
     * @param  list<CalendarEvent>  $events  The events, in the server's order.
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<array{registrationId: string, registrationTag: string, eventId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, heldUp: list<HeldUpRegistration>, documents: list<DocumentSummary>, links: list<EventLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>
     */
    private function rows(array $events, \DateTimeImmutable $now): array
    {
        $zone = $this->organization->zone();
        $rows = [];
        foreach ($events as $event) {
            $registration = $event->yours?->registration;
            if ($registration === null) {
                continue;
            }
            $rows[] = [
                'registrationId' => $registration->id,
                'registrationTag' => $registration->etag,
                'eventId' => $event->id,
                'title' => $event->title,
                'level' => $event->severalPricingLevels === true ? $registration->pricingLevel?->name : null,
                'href' => $this->urls->route('events.event', ['eventId' => $event->id]),
                'when' => self::when($event, $zone, $now),
                'where' => self::where($event),
                'paying' => $registration->state === RegistrationState::AwaitingPayment,
                'cancelable' => $registration->mayCancel,
                'levelChangeOpen' => $registration->mayChangePricingLevel,
                'levelChangeWords' => $registration->mayChangePricingLevel ? null : OptionChangeWords::notNow($registration, $zone),
                'givenBack' => $event->terms === null || ! $registration->mayCancel ? '' : TermsWords::withFee(TermsWords::givenBack(TermsWords::forRegistration($event->terms, $registration->fullRefundUntil), $now, MemberSides::paid($event)), TermsWords::feeKept($registration, $event, $now, $zone)),
                'restsOn' => $registration->restsOn,
                'heldUp' => $registration->heldUp,
                'documents' => $event->documents ?? [],
                'links' => $event->links ?? [],
                'itemIds' => $event->itemIds ?? [],
                'toSign' => $this->toSign->yours($event),
                'started' => $event->started === true,
                'passIssued' => $registration->passIssuedAt !== null,
                'messageOpen' => $registration->mayMessage,
                'messagesUntil' => $registration->mayMessageUntil,
                'messageCount' => $registration->messageCount,
            ];
        }

        return $rows;
    }

    /**
     * A page of every registration the person holds, added to the request's pool, as {@see all()} reads it;
     * null for nobody signed in.
     *
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @param  ?Attendance  $attendance  The attendance the list is kept to; null for every registration.
     * @param  ?RegistrationSort  $sort  The order asked; null for the server's own.
     * @return ?PendingCall<RegistrationList>
     */
    public function askAll(?string $cursor, ?Attendance $attendance = null, ?RegistrationSort $sort = null): ?PendingCall
    {
        $token = $this->person->token();

        return $token instanceof CurrentToken ? $this->pool->listPersonEventRegistrations($token->person->id, attendance: $attendance, sort: $sort, cursor: $cursor, limit: self::PAGE, returnTotalSize: true) : null;
    }

    /**
     * A page of every registration the person holds, canceled ones included, as the server lists them.
     *
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @param  ?Attendance  $attendance  The attendance the list is kept to; null for every registration.
     * @param  ?RegistrationSort  $sort  The order asked; null for the server's own.
     * @param  ?PendingCall<RegistrationList>  $asked  The page, asked with the same arguments ({@see askAll()}); null to read it here.
     */
    public function all(?string $cursor, ?Attendance $attendance = null, ?RegistrationSort $sort = null, ?PendingCall $asked = null): RegistrationList|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $list = $asked !== null ? $asked->answer() : $this->of($token->person->id, $cursor, $attendance, $sort);

        return $list instanceof Refusal ? $this->refusals->forPerson($list, 'listPersonEventRegistrations') : $list;
    }

    /**
     * A page of every registration of the person named, canceled ones included, as the server lists them
     * to the person signed in: their own, or their child's, which the server gives a guardian while the
     * child is under 18. Who may read them is the server's to say; its refusal is answered as it is.
     *
     * @param  string  $personId  The person whose registrations are read.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @param  ?Attendance  $attendance  The attendance the list is kept to; null for every registration.
     * @param  ?RegistrationSort  $sort  The order asked; null for the server's own.
     */
    public function of(string $personId, ?string $cursor, ?Attendance $attendance = null, ?RegistrationSort $sort = null): RegistrationList|Refusal
    {
        return $this->pool->listPersonEventRegistrations($personId, attendance: $attendance, sort: $sort, cursor: $cursor, limit: self::PAGE, returnTotalSize: true)->answer();
    }

    /**
     * How a registration stands, in plain words.
     *
     * @param  RegistrationState|string  $state  The server's state; a word this frontend does not know is said plainly.
     */
    public static function stateWords(RegistrationState|string $state): string
    {
        return match ($state) {
            RegistrationState::Confirmed => 'Registered',
            RegistrationState::AwaitingPayment => 'Payment going through',
            RegistrationState::Canceled => 'Canceled',
            default => 'Not known',
        };
    }

    /**
     * What a registration canceled with its event says of the money paid for it that is not refunded
     * yet (docs/design.md EVT-8): "$25.00 not refunded yet. The treasurer will refund it."; null where
     * nothing is owed back, or the server does not say.
     *
     * @param  Registration  $registration  The registration.
     */
    public static function refundOwedWords(Registration $registration): ?string
    {
        return $registration->refundOwed === null ? null : MoneyWords::money($registration->refundOwed).' not refunded yet. The treasurer will refund it.';
    }

    /**
     * When it next meets, as a line says it: "Sat 21 November, 10:00 am": the first meeting that has not
     * ended, or the first of all.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public static function when(CalendarEvent $event, \DateTimeZone $zone, \DateTimeImmutable $now): string
    {
        $meetings = $event->meetings;
        usort($meetings, static fn (CalendarMeeting $one, CalendarMeeting $other): int => $one->startsAt <=> $other->startsAt);
        $next = array_values(array_filter($meetings, static fn (CalendarMeeting $meeting): bool => $meeting->endsAt > $now))[0] ?? $meetings[0] ?? null;

        return $next === null ? '' : $next->startsAt->setTimezone($zone)->format('D j F, g:i a');
    }

    /**
     * Where it is: its area's name, online, or the words of a place elsewhere.
     *
     * @param  CalendarEvent  $event  The event.
     */
    private static function where(CalendarEvent $event): ?string
    {
        $place = $event->place;

        return match (true) {
            $place === null => null,
            $place->type === EventPlaceType::Area => $place->area?->name,
            $place->type === EventPlaceType::Online => 'Online',
            default => $place->words,
        };
    }
}
