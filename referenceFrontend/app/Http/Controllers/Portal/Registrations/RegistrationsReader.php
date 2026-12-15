<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiPool;
use App\ApiClient\Attendance;
use App\ApiClient\CurrentToken;
use App\ApiClient\DocumentSummary;
use App\ApiClient\LinkedRegistration;
use App\ApiClient\PendingCall;
use App\ApiClient\ProgramLink;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationRestsOn;
use App\ApiClient\RegistrationSort;
use App\ApiClient\RegistrationState;
use App\ApiClient\Session;
use App\ApiClient\SessionLink;
use App\ApiClient\SessionList;
use App\ApiClient\SessionPlaceType;
use App\Contracts\PooledReader;
use App\Http\Controllers\Public\Sessions\MemberSides;
use App\Http\Controllers\Public\Sessions\TermsWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Sessions\SessionDocumentsToSign;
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
 * - **Coming up:** the sessions the server lists as theirs (`listSessions` with `mine`) that are not over,
 *   from today through the longest span the server lists at once, each with when and where, how the
 *   registration stands and whether it may be canceled now from `yours`, and what canceling now gives
 *   back, from the session's terms, what the registration rests on and what rests on it, and the
 *   documents its class's program carries, as the session's `documents` give them, and what of them is
 *   still theirs to sign, as `yours.toSign` names it, and the Store items it lists, as the session's `itemIds`
 *   give them (EVT-45). The card "Yours" draws the next of them.
 * - **Every registration:** their registrations as the server lists them (`listPersonRegistrations`),
 *   canceled ones included, a page at a time, each with the documents its class's program carries, as
 *   the registration's `documents` give them, and the Store items its session lists, as its `itemIds` give them; and, the same way, a child's, for their guardian's page of
 *   them ({@see ShowChildRegistrations}).
 *
 * Nothing is counted or decided here: a state is the server's, and what canceling gives back is said
 * from the terms the server states.
 *
 * On the home, the card asks for its own list with the page's other reads ({@see self::ask()}), beside
 * the calendar's, for every person: it is never read alone after them. It is bound for the request, so
 * the card reads the call the home asked.
 */
final class RegistrationsReader implements PooledReader
{
    /** The most days the server lists sessions for at once. */
    public const int DAYS = 92;

    /** The most sessions read for one span. */
    public const int MOST = 200;

    /** How many registrations a page of every registration holds. */
    public const int PAGE = 20;

    /** @var ?PendingCall<SessionList> The person's sessions coming up, asked with the page's other reads; null where they were not. */
    private ?PendingCall $coming = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  Each session's page.
     * @param  SessionDocumentsToSign  $toSign  What of each is still the person's to sign, with the page that signs it.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly PortalPerson $person,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
        private readonly SessionDocumentsToSign $toSign,
    ) {}

    /**
     * Ask, once, for the person's sessions coming up, with the page's other reads.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->coming === null) {
            $this->coming = $this->pool->listSessions(...self::comingAsked(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone())));
        }
    }

    /**
     * The sessions coming up that the person is registered for, the soonest first.
     *
     * Each carries what the registration rests on and the registrations linked to it
     * (docs/design.md CERT-5), as `yours` answers them, the documents its program carries that the
     * server gives the person (CNT-7), what of them is still theirs to sign (`yours.toSign`), and
     * whether the class has started, as the session's `started` says it.
     *
     * Each carries its registration's version tag as `yours` gives it, which Cancel sends back, with no
     * read of its own.
     *
     * @return list<array{registrationId: string, registrationTag: string, sessionId: string, programId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>, documents: list<DocumentSummary>, programLinks: list<ProgramLink>, links: list<SessionLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>|ShownRefusal
     */
    public function coming(): array|ShownRefusal
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $result = $this->comingRead($now);

        return $result instanceof ShownRefusal ? $result : $this->rows($result, $now);
    }

    /**
     * The next sessions coming up that the person is registered for, the soonest first, as {@see coming()}
     * gives them first: for the card "Yours" on their home.
     *
     * @param  int  $count  How many.
     * @return list<array{registrationId: string, registrationTag: string, sessionId: string, programId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>, documents: list<DocumentSummary>, programLinks: list<ProgramLink>, links: list<SessionLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>|ShownRefusal
     */
    public function next(int $count): array|ShownRefusal
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $result = $this->comingRead($now);

        return $result instanceof ShownRefusal ? $result : array_slice($this->rows($result, $now), 0, $count);
    }

    /**
     * The sessions the server lists as the person's from today through the longest span it lists at once,
     * those not over: from the call asked with the page's other reads where there is one, else read now.
     *
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<Session>|ShownRefusal
     */
    private function comingRead(\DateTimeImmutable $now): array|ShownRefusal
    {
        $result = $this->coming !== null ? $this->coming->answer() : $this->pool->listSessions(...self::comingAsked($now->setTimezone($this->organization->zone())))->answer();

        return $result instanceof Refusal ? $this->refusals->forPerson($result, 'listSessions') : $result->items;
    }

    /**
     * What listSessions is asked for the person's sessions coming up, by the operation's names for its fields.
     *
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone.
     * @return array{from: string, until: string, coming: bool, mine: bool, limit: int}
     */
    private static function comingAsked(\DateTimeImmutable $today): array
    {
        return ['from' => $today->format('Y-m-d'), 'until' => $today->modify('+'.self::DAYS.' days')->format('Y-m-d'), 'coming' => true, 'mine' => true, 'limit' => self::MOST];
    }

    /**
     * The sessions the person is registered for, each as a line of what is coming up draws it.
     *
     * @param  list<Session>  $sessions  The sessions, in the server's order.
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<array{registrationId: string, registrationTag: string, sessionId: string, programId: string, title: string, level: ?string, href: string, when: string, where: ?string, paying: bool, cancelable: bool, levelChangeOpen: bool, levelChangeWords: ?string, givenBack: string, restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>, documents: list<DocumentSummary>, programLinks: list<ProgramLink>, links: list<SessionLink>, itemIds: list<string>, toSign: list<array{documentId: string, title: string, href: string}>, started: bool, passIssued: bool, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}>
     */
    private function rows(array $sessions, \DateTimeImmutable $now): array
    {
        $zone = $this->organization->zone();
        $rows = [];
        foreach ($sessions as $session) {
            $registration = $session->yours?->registration;
            if ($registration === null) {
                continue;
            }
            $rows[] = [
                'registrationId' => $registration->id,
                'registrationTag' => $registration->etag,
                'sessionId' => $session->id,
                'programId' => $session->program->id,
                'title' => $session->title,
                'level' => $session->severalPricingLevels === true ? $registration->pricingLevel?->name : null,
                'href' => $this->urls->route('sessions.show', ['sessionId' => $session->id]),
                'when' => self::when($session, $zone),
                'where' => self::where($session),
                'paying' => $registration->state === RegistrationState::AwaitingPayment,
                'cancelable' => $registration->mayCancel,
                'levelChangeOpen' => $registration->mayChangePricingLevel,
                'levelChangeWords' => $registration->mayChangePricingLevel ? null : OptionChangeWords::notNow($registration, $zone),
                'givenBack' => $session->effectiveTerms === null || ! $registration->mayCancel ? '' : TermsWords::withFee(TermsWords::givenBack(TermsWords::forRegistration($session->effectiveTerms, $registration->fullRefundUntil), $now, MemberSides::paid($session)), TermsWords::feeKept($registration, $session, $now, $zone)),
                'restsOn' => $registration->restsOn,
                'linked' => $registration->linked,
                'documents' => $session->documents ?? [],
                'programLinks' => $session->programLinks ?? [],
                'links' => $session->links ?? [],
                'itemIds' => $session->itemIds ?? [],
                'toSign' => $this->toSign->yours($session),
                'started' => $session->started === true,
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

        return $token instanceof CurrentToken ? $this->pool->listPersonRegistrations($token->person->id, attendance: $attendance, sort: $sort, cursor: $cursor, limit: self::PAGE, returnTotalSize: true) : null;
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

        return $list instanceof Refusal ? $this->refusals->forPerson($list, 'listPersonRegistrations') : $list;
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
        return $this->pool->listPersonRegistrations($personId, attendance: $attendance, sort: $sort, cursor: $cursor, limit: self::PAGE, returnTotalSize: true)->answer();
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
     * What a registration canceled with its session says of the money paid for it that is not refunded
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
     * When it starts, as a line says it: "Sat 21 November, 10:00 am".
     *
     * @param  Session  $session  The session.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function when(Session $session, \DateTimeZone $zone): string
    {
        return $session->startsAt->setTimezone($zone)->format('D j F, g:i a');
    }

    /**
     * Where it is: its area's name, online, or the words of a place elsewhere.
     *
     * @param  Session  $session  The session.
     */
    private static function where(Session $session): ?string
    {
        $place = $session->place;

        return match (true) {
            $place === null => null,
            $place->type === SessionPlaceType::Area => $place->area?->name,
            $place->type === SessionPlaceType::Online => 'Online',
            default => $place->words,
        };
    }
}
