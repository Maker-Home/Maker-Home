<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\ApiClient\SessionRequestMessage;
use App\ApiClient\SessionRequestStatus;

/**
 * A class suggestion and its thread of messages (EVT-17, EVT-46), read through `listSessionRequests` and
 * `listSessionRequestMessages`.
 *
 * The API reads no session request by itself, so the suggestion is found in the list, page by page, and
 * the thread is its newest messages, one page of them.
 */
final readonly class SuggestionThreads
{
    /** The largest page the API gives. */
    public const int PAGE = 200;

    /** How many of a thread's messages are drawn: the newest. */
    public const int MESSAGES = 100;

    /** Reads in the request's pool. */
    public function __construct(private ApiPool $pool) {}

    /**
     * The suggestion of that id, open or ended, among every one the caller may list.
     *
     * @return SessionRequest|Refusal|null Null where no suggestion the caller may list has it.
     */
    public function suggestion(string $sessionRequestId): SessionRequest|Refusal|null
    {
        $cursor = null;
        do {
            $page = $this->pool->listSessionRequests(suggestion: true, cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $request) {
                if ($request->id === $sessionRequestId) {
                    return $request;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return null;
    }

    /**
     * The newest messages of a suggestion's thread, newest first.
     *
     * @return list<SessionRequestMessage>|Refusal
     */
    public function messages(string $sessionRequestId): array|Refusal
    {
        $page = $this->pool->listSessionRequestMessages($sessionRequestId, limit: self::MESSAGES)->answer();

        return $page instanceof Refusal ? $page : $page->items;
    }

    /** Whether a suggestion takes a new message: it names an area and is open. */
    public static function open(SessionRequest $suggestion): bool
    {
        return $suggestion->suggestion?->area !== null && $suggestion->status === SessionRequestStatus::Open;
    }
}
