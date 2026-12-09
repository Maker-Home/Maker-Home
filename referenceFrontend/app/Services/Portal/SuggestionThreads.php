<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassRequest;
use App\ApiClient\ClassRequestMessage;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\Refusal;

/**
 * A class suggestion and its thread of messages (docs/design.md EVT-17, EVT-46), as the person's page and the
 * Suggestions tab read them (`listPersonClassRequests`, `listClassRequests`, `listClassRequestMessages`): the API
 * reads no class request by itself, so the suggestion is found in the lists, page by page, and the thread is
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
     * @param  string  $classRequestId  Its id.
     * @param  ?string  $personId  The person whose own it is; null for the admins' list.
     * @return ClassRequest|Refusal|null Null where no suggestion the caller may list has it.
     */
    public function suggestion(string $classRequestId, ?string $personId): ClassRequest|Refusal|null
    {
        $cursor = null;
        do {
            $page = ($personId === null
                ? $this->pool->listClassRequests(suggestion: true, cursor: $cursor, limit: self::PAGE)
                : $this->pool->listPersonClassRequests($personId, suggestion: true, cursor: $cursor, limit: self::PAGE))->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $request) {
                if ($request->id === $classRequestId) {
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
     * @param  string  $classRequestId  The suggestion's id.
     * @return list<ClassRequestMessage>|Refusal
     */
    public function messages(string $classRequestId): array|Refusal
    {
        $page = $this->pool->listClassRequestMessages($classRequestId, limit: self::MESSAGES)->answer();

        return $page instanceof Refusal ? $page : $page->items;
    }

    /**
     * Whether a suggestion takes a new message: it names an area and is open.
     *
     * @param  ClassRequest  $suggestion  The suggestion.
     */
    public static function open(ClassRequest $suggestion): bool
    {
        return $suggestion->suggestion?->area !== null && $suggestion->status === ClassRequestStatus::Open;
    }
}
