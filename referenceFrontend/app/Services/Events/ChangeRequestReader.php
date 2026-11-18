<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\Refusal;

/**
 * One request to move or cancel a class, by its id (docs/design.md EVT-11). The server reads a request
 * only among its class's (`listEventChangeRequests`): every one to an admin who runs events, and to an
 * instructor only those they asked. One page is read, as large as a list gives, newest first, which holds
 * every request a class gets.
 */
final readonly class ChangeRequestReader
{
    /** How many are read: one page, as large as a list gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The request.
     *
     * @param  string  $eventId  Its class.
     * @param  string  $requestId  The request.
     * @return EventChangeRequest|Refusal|null The request; the server's refusal of the list; or null where
     *                                         the class has no such request the caller may read.
     */
    public function find(string $eventId, string $requestId): EventChangeRequest|Refusal|null
    {
        $requests = $this->api->listEventChangeRequests($eventId, null, self::MOST);
        if ($requests instanceof Refusal) {
            return $requests;
        }
        foreach ($requests->items as $request) {
            if ($request->id === $requestId) {
                return $request;
            }
        }

        return null;
    }
}
