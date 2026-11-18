<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationState;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * Who is registered for an event, for the admins' page of it (docs/design.md ADM-1, EVT-3,
 * `listEventRegistrations`): each person by name, how their registration stands and whether they are
 * current in the waiver the event asks, the first registered first, canceled ones included, a page at a
 * time. It is read only for a person the API says may see every registration; Add a person and Cancel are
 * offered only to one it says may manage them. The server leaves out a person the admin may not be given.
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
     * The list for the page, where the admin may see it.
     *
     * @param  string  $eventId  The event.
     * @param  ?string  $cursor  The page's cursor; null for the first.
     * @return array{shown: bool, manage: bool, list: ?RegistrantList, refused: ?ShownRefusal} `shown` is
     *                                                                                         false where
     *                                                                                         the card is
     *                                                                                         not drawn.
     */
    public function of(string $eventId, ?string $cursor): array
    {
        if (! $this->person->holds(PermissionKey::EventsRegistrationViewAll)) {
            return ['shown' => false, 'manage' => false, 'list' => null, 'refused' => null];
        }
        $list = $this->api->listEventRegistrations($eventId, $cursor, self::PAGE);

        return [
            'shown' => true,
            'manage' => $this->person->holds(PermissionKey::EventsRegistrationManage),
            'list' => $list instanceof Refusal ? null : $list,
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listEventRegistrations') : null,
        ];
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
     * Whether the person is current in the waiver, in plain words.
     *
     * @param  ?bool  $current  The server's answer; null where the event asks none.
     */
    public static function waiver(?bool $current): string
    {
        return match ($current) {
            true => 'Signed',
            false => 'Not signed',
            null => 'Not required',
        };
    }
}
