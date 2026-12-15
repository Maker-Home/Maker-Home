<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\CheckInToSign;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonReference;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationState;
use App\ApiClient\Relationship;
use App\ApiClient\Session;
use App\ApiClient\SessionInclude;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\MoneyWords;
use App\Support\Api\ShownRefusal;

/**
 * Who is registered for a session, for the admins' page of it (docs/design.md ADM-1, EVT-3,
 * `listSessionRegistrations`): each person by name, how their registration stands and what the session asks
 * that they still have to sign, the first registered first, canceled ones included, a page at a
 * time: the first from the session's read, which names it as an include (`registrations`, API-25), and a later one
 * from the list. It is drawn only for a person who may call `listSessionRegistrations`; the page draws Add a person,
 * Cancel and Send a new pass (EVT-33) each by the operation it calls. The server leaves out a person the admin may not be given.
 * A canceled registration whose money is not refunded yet says how much, led to the payment it is owed on for an
 * admin who may read payments ({@see refundOwed()}).
 */
final readonly class SessionRegistrants
{
    /** How many registrations a page of the list holds. */
    public const int PAGE = 50;

    /** The query field that carries the list's cursor. */
    public const string CURSOR = 'registrationsCursor';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  What the admin may do.
     * @param  RefusalsForPeople  $refusals  A refused list as the page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * A later page of the registrations, added to the request's pool, as {@see of()} reads it; null for the
     * first, which the session's read gives, and where the admin may not list them.
     *
     * @param  string  $sessionId  The session.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @param  list<Relationship>  $relationships  What the admin is to the session.
     * @return ?PendingCall<RegistrantList>
     */
    public function ask(string $sessionId, ?string $cursor, array $relationships = []): ?PendingCall
    {
        return $cursor !== null && $this->person->mayCallAs('listSessionRegistrations', $relationships) ? $this->pool->listSessionRegistrations($sessionId, $cursor, self::PAGE, returnTotalSize: true) : null;
    }

    /**
     * The list for the page, where the admin may see it; `shown` is false where the card is not drawn. The first
     * page is the session's include; a later one is the list's.
     *
     * @param  Session  $session  The session, read with its registrations included.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @param  list<Relationship>  $relationships  What the admin is to the session, as its read names them: its instructor reads its roster.
     * @param  ?PendingCall<RegistrantList>  $asked  A later page, asked with the same arguments ({@see ask()}); null to read it here.
     * @return array{shown: bool, paymentOf: array<string, string>, list: ?RegistrantList, refused: ?ShownRefusal} `paymentOf` is the payment each canceled registration's money is owed on, by the registration's id, for an admin who may read payments; empty otherwise.
     */
    public function of(Session $session, ?string $cursor, array $relationships = [], ?PendingCall $asked = null): array
    {
        if (! $this->person->mayCallAs('listSessionRegistrations', $relationships)) {
            return ['shown' => false, 'paymentOf' => [], 'list' => null, 'refused' => null];
        }
        $list = $cursor === null ? $this->first($session) : ($asked ?? $this->pool->listSessionRegistrations($session->id, $cursor, self::PAGE, returnTotalSize: true))->answer();
        if ($list instanceof ShownRefusal) {
            return ['shown' => true, 'paymentOf' => [], 'list' => null, 'refused' => $list];
        }
        $paymentOf = [];
        if (! $list instanceof Refusal && $this->person->mayCall('readPayment')) {
            foreach ($list->items as $registrant) {
                if (self::refundOwed($registrant) !== null && $registrant->money?->paymentId !== null) {
                    $paymentOf[$registrant->id] = $registrant->money->paymentId;
                }
            }
        }

        return [
            'shown' => true,
            'paymentOf' => $paymentOf,
            'list' => $list instanceof Refusal ? null : $list,
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listSessionRegistrations') : null,
        ];
    }

    /**
     * The first page of the registrations, as the session's read gave it; why it was not given, as the card draws
     * a refusal in its place.
     *
     * @param  Session  $session  The session, read with its registrations included.
     */
    private function first(Session $session): RegistrantList|ShownRefusal
    {
        return $session->included->registrations
            ?? IncludeStatus::shownOf($session->includable, $session->includeWaiting, SessionInclude::Registrations, 'this session\'s registrations');
    }

    /**
     * What of a canceled registration is not refunded yet, as its row says it: "$25.00 not refunded yet";
     * null where nothing is owed back, it is not canceled, or the server gives the admin none of its money.
     *
     * @param  Registrant  $registrant  The registration.
     */
    public static function refundOwed(Registrant $registrant): ?string
    {
        $owed = $registrant->money?->refundOwed;

        return $registrant->state !== RegistrationState::Canceled || $owed === null ? null : MoneyWords::money($owed).' not refunded yet';
    }

    /**
     * How a registration stands, in plain words.
     *
     * @param  RegistrationState|string  $state  The server's state.
     */
    public static function state(RegistrationState|string $state): string
    {
        return match ($state) {
            RegistrationState::Confirmed => 'Registered',
            RegistrationState::AwaitingPayment => 'Waiting for payment',
            RegistrationState::Canceled => 'Canceled',
            default => 'Not known',
        };
    }

    /**
     * The line under the name of a person registered with a session walk-in code (docs/design.md EVT-40):
     * "Walk-in. Let in by Sample Instructor."
     *
     * @param  PersonReference  $by  The instructor whose code it was made with, as the server names them.
     */
    public static function walkIn(PersonReference $by): string
    {
        return 'Walk-in. Let in by '.$by->name.'.';
    }

    /**
     * What the person still has to sign, by title, joined with commas: "Membership agreement, Shop rules",
     * or "Nothing" where nothing is left or the session asks nothing.
     *
     * @param  list<CheckInToSign>  $toSign  The documents the server says they still have to sign, in order.
     */
    public static function toSign(array $toSign): string
    {
        return $toSign === [] ? 'Nothing' : implode(', ', array_map(static fn (CheckInToSign $document): string => $document->title, $toSign));
    }
}
