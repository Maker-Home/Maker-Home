<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PurchaseList;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The seats being held at an event, for the admins' page of it (docs/design.md EVT-6, SEC-13,
 * `listEventPurchases`): each open purchase of seats with its seats, since and until when it holds them,
 * and whether it is being paid, the newest first. It names nobody. It is drawn only for a person the API
 * says may see every registration; "Let go" is offered only to one it says may manage them.
 */
final readonly class EventHolds
{
    /** How many holds the card lists. */
    public const int PAGE = 50;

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
     * The holds for the page, where the admin may see them.
     *
     * @param  string  $eventId  The event.
     * @return array{shown: bool, manage: bool, list: ?PurchaseList, refused: ?ShownRefusal} `shown` is false
     *                                                                                       where the card
     *                                                                                       is not drawn.
     */
    public function of(string $eventId): array
    {
        if (! $this->person->holds(PermissionKey::EventsRegistrationViewAll)) {
            return ['shown' => false, 'manage' => false, 'list' => null, 'refused' => null];
        }
        $list = $this->api->listEventPurchases($eventId, null, null, self::PAGE);

        return [
            'shown' => true,
            'manage' => $this->person->holds(PermissionKey::EventsRegistrationManage),
            'list' => $list instanceof Refusal ? null : $list,
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listEventPurchases') : null,
        ];
    }
}
