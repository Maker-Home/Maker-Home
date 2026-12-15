<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\ApiClient\SessionRequestMessage;
use App\ApiClient\SessionRequestStatus;

/**
 * A class suggestion and its thread of messages (docs/design.md EVT-17, EVT-46), as the person's page and the
 * Suggestions tab read them (`listPersonSessionRequests`, `listSessionRequests`, `listSessionRequestMessages`): the API
 * reads no session request by itself, so the suggestion is found in the lists, page by page, and the thread is
 * its newest messages, one page of them.
 */
final readonly class SuggestionThreads
{
    /** The largest page the API gives. */
    public const int PAGE = 200;

    /** How many of a thread's messages are drawn: the newest. */
    public const int MESSAGES = 100;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * A suggestion, open or ended: among a person's own where a person is given, and else among every one the
     * caller may list.
     *
     * @param  string  $sessionRequestId  Its id.
     * @param  ?string  $personId  The person whose own it is; null for the admins' list.
     * @return SessionRequest|Refusal|null Null where no suggestion the caller may list has it.
     */
    public function suggestion(string $sessionRequestId, ?string $personId): SessionRequest|Refusal|null
    {
        $cursor = null;
        do {
            $page = ($personId === null
                ? $this->pool->listSessionRequests(suggestion: true, cursor: $cursor, limit: self::PAGE)
                : $this->pool->listPersonSessionRequests($personId, suggestion: true, cursor: $cursor, limit: self::PAGE))->answer();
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
     * @param  string  $sessionRequestId  The suggestion's id.
     * @return list<SessionRequestMessage>|Refusal
     */
    public function messages(string $sessionRequestId): array|Refusal
    {
        $page = $this->pool->listSessionRequestMessages($sessionRequestId, limit: self::MESSAGES)->answer();

        return $page instanceof Refusal ? $page : $page->items;
    }

    /**
     * Whether a suggestion takes a new message: it names an area and is open.
     *
     * @param  SessionRequest  $suggestion  The suggestion.
     */
    public static function open(SessionRequest $suggestion): bool
    {
        return $suggestion->suggestion?->area !== null && $suggestion->status === SessionRequestStatus::Open;
    }
}
