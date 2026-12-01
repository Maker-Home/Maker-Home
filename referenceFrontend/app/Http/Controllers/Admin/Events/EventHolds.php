<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\PurchaseList;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The seats being held at an event, for the admins' page of it (docs/design.md EVT-6, SEC-13,
 * `listEventPurchases`): each open purchase of seats with its seats, since and until when it holds them,
 * and whether it is being paid, the newest first. It names nobody. It is drawn only for a person who may
 * call `listEventPurchases`; the page draws "Let go" disabled for one who may not call `cancelEventPurchase`.
 */
final readonly class EventHolds
{
    /** How many holds the card lists. */
    public const int PAGE = 50;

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
     * The holds, added to the request's pool, as {@see of()} reads them; null where the admin may not see them.
     *
     * @param  string  $eventId  The event.
     * @return ?PendingCall<PurchaseList>
     */
    public function ask(string $eventId): ?PendingCall
    {
        return $this->person->mayCall('listEventPurchases') ? $this->pool->listEventPurchases($eventId, null, null, self::PAGE) : null;
    }

    /**
     * The holds for the page, where the admin may see them; `shown` is false where the card is not drawn.
     *
     * @param  string  $eventId  The event.
     * @param  ?PendingCall<PurchaseList>  $asked  The holds, asked ({@see ask()}); null to read them here.
     * @return array{shown: bool, list: ?PurchaseList, refused: ?ShownRefusal}
     */
    public function of(string $eventId, ?PendingCall $asked = null): array
    {
        if (! $this->person->mayCall('listEventPurchases')) {
            return ['shown' => false, 'list' => null, 'refused' => null];
        }
        $list = $asked !== null ? $asked->answer() : $this->pool->listEventPurchases($eventId, null, null, self::PAGE)->answer();

        return [
            'shown' => true,
            'list' => $list instanceof Refusal ? null : $list,
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listEventPurchases') : null,
        ];
    }
}
