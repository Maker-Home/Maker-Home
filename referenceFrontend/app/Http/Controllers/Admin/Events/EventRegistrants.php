<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckInToSign;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationState;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\MoneyWords;
use App\Support\Api\ShownRefusal;

/**
 * Who is registered for an event, for the admins' page of it (docs/design.md ADM-1, EVT-3,
 * `listEventRegistrations`): each person by name, how their registration stands and what the event asks
 * that they still have to sign, the first registered first, canceled ones included, a page at a
 * time. It is read only for a person the API says may see every registration; Add a person and Cancel are
 * drawn disabled for one it says may not manage them, and Send a new pass for one it says may not send a
 * registration a new class pass (EVT-33). The server leaves out a person the admin may not be given.
 * A canceled registration whose money is not refunded yet says how much, led to the payment it is owed on for an
 * admin who may read payments ({@see refundOwed()}).
 */
final readonly class EventRegistrants
{
    /** How many registrations a page of the list holds. */
    public const int PAGE = 50;

    /** The query field that carries the list's cursor. */
    public const string CURSOR = 'registrationsCursor';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  What the admin may do.
     * @param  RefusalsForPeople  $refusals  A refused list as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The list for the page, where the admin may see it; `shown` is false where the card is not drawn.
     *
     * @param  string  $eventId  The event.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @return array{shown: bool, mayManage: bool, maySendPass: bool, paymentOf: array<string, string>, list: ?RegistrantList, refused: ?ShownRefusal} `paymentOf` is the payment each canceled registration's money is owed on, by the registration's id, for an admin who may read payments; empty otherwise.
     */
    public function of(string $eventId, ?string $cursor): array
    {
        if (! $this->person->holds(PermissionKey::EventsRegistrationViewAll)) {
            return ['shown' => false, 'mayManage' => $this->person->holds(PermissionKey::EventsRegistrationManage), 'maySendPass' => $this->person->holds(PermissionKey::EventsEventRegistrationReissuePass, PermissionKey::EventsEventRegistrationMineReissuePass), 'paymentOf' => [], 'list' => null, 'refused' => null];
        }
        $list = $this->api->listEventRegistrations($eventId, $cursor, self::PAGE);
        $paymentOf = [];
        if (! $list instanceof Refusal && $this->person->holds(PermissionKey::MoneyPaymentView)) {
            foreach ($list->items as $registrant) {
                if (self::refundOwed($registrant) !== null && $registrant->money?->paymentId !== null) {
                    $paymentOf[$registrant->id] = $registrant->money->paymentId;
                }
            }
        }

        return [
            'shown' => true,
            'mayManage' => $this->person->holds(PermissionKey::EventsRegistrationManage),
            'maySendPass' => $this->person->holds(PermissionKey::EventsEventRegistrationReissuePass, PermissionKey::EventsEventRegistrationMineReissuePass),
            'paymentOf' => $paymentOf,
            'list' => $list instanceof Refusal ? null : $list,
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listEventRegistrations') : null,
        ];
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
     * The line under the name of a person registered with an event walk-in code (docs/design.md EVT-40):
     * "Walk-in. Let in by Sample Instructor."
     *
     * @param  PersonSummary  $by  The instructor whose code it was made with, as the server names them.
     */
    public static function walkIn(PersonSummary $by): string
    {
        return 'Walk-in. Let in by '.$by->name.'.';
    }

    /**
     * What the person still has to sign, by title, joined with commas: "Membership agreement, Shop rules",
     * or "Nothing" where nothing is left or the event asks nothing.
     *
     * @param  list<CheckInToSign>  $toSign  The documents the server says they still have to sign, in order.
     */
    public static function toSign(array $toSign): string
    {
        return $toSign === [] ? 'Nothing' : implode(', ', array_map(static fn (CheckInToSign $document): string => $document->title, $toSign));
    }
}
