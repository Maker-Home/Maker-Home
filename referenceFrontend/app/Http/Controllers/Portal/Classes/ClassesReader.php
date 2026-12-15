<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramList;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\ApiClient\SessionRequestList;
use App\ApiClient\SessionRequestStatus;

/**
 * What the member's page of classes lists (docs/design.md EVT-17), every page of each that the server
 * has: the class programs the person can come to (`listPrograms` with type class, and the words searched for where there are some), in the server's order, and the person's open
 * requests (`listPersonSessionRequests`), newest first. A refusal of any page is the answer.
 */
final readonly class ClassesReader
{
    /** The most pages of a list it reads. */
    public const int MOST_PAGES = 20;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The first page of the programs, added to the request's pool, as {@see programs()} reads it.
     *
     * @param  ?string  $search  The words the server searches the names for; null for every program.
     * @return PendingCall<ProgramList>
     */
    public function askPrograms(?string $search = null): PendingCall
    {
        return $this->pool->listPrograms(search: $search, type: ProgramType::ClassValue);
    }

    /**
     * The first page of a person's open requests, added to the request's pool, as {@see openRequests()} reads it.
     *
     * @param  string  $personId  The person.
     * @return PendingCall<SessionRequestList>
     */
    public function askOpenRequests(string $personId): PendingCall
    {
        return $this->pool->listPersonSessionRequests($personId, null, SessionRequestStatus::Open);
    }

    /**
     * Every program the person can come to, or those whose name holds the words searched for.
     *
     * @param  ?PendingCall<ProgramList>  $first  The first page, asked ({@see askPrograms()}) with the same words; null to read it here.
     * @param  ?string  $search  The words the server searches the names for; null for every program.
     * @return list<Program>|Refusal
     */
    public function programs(?PendingCall $first = null, ?string $search = null): array|Refusal
    {
        $programs = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listPrograms(search: $search, type: ProgramType::ClassValue, cursor: $cursor)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $programs = [...$programs, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $programs;
    }

    /**
     * Every open request of the person, for a program or a suggestion.
     *
     * @param  string  $personId  The person signed in.
     * @param  ?PendingCall<SessionRequestList>  $first  The first page, asked ({@see askOpenRequests()}); null to read it here.
     * @return list<SessionRequest>|Refusal
     */
    public function openRequests(string $personId, ?PendingCall $first = null): array|Refusal
    {
        $requests = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listPersonSessionRequests($personId, null, SessionRequestStatus::Open, null, $cursor)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $requests = [...$requests, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $requests;
    }
}
