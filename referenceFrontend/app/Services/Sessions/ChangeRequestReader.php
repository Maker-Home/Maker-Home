<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\SessionChangeRequest;
use App\ApiClient\SessionChangeRequestList;

/**
 * One request to move or cancel a class, by its id (docs/design.md EVT-11). The server reads a request
 * only among its class's (`listSessionChangeRequests`): every one to an admin who runs sessions, and to an
 * instructor only those they asked. One page is read, as large as a list gives, newest first, which holds
 * every request a class gets.
 */
final readonly class ChangeRequestReader
{
    /** How many are read: one page, as large as a list gives. */
    public const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The class's requests, asked together with whatever else the page asks before it answers any.
     *
     * @param  string  $sessionId  Its class.
     * @return PendingCall<SessionChangeRequestList>
     */
    public function ask(string $sessionId): PendingCall
    {
        return $this->pool->listSessionChangeRequests($sessionId, null, self::MOST);
    }

    /**
     * The request.
     *
     * @param  string  $sessionId  Its class.
     * @param  string  $requestId  The request.
     * @param  ?PendingCall<SessionChangeRequestList>  $asked  The class's requests, asked already ({@see ask()}); null to ask them now.
     * @return SessionChangeRequest|Refusal|null The request; the server's refusal of the list; or null where
     *                                           the class has no such request the caller may read.
     */
    public function find(string $sessionId, string $requestId, ?PendingCall $asked = null): SessionChangeRequest|Refusal|null
    {
        $requests = ($asked ?? $this->ask($sessionId))->answer();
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
