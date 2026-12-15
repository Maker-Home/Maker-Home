<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramList;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;

/**
 * What the member's page of classes lists (docs/design.md EVT-17, POR-8): every page the server has of the
 * class programs the person can come to (`listPrograms` with type class), in the server's order. A refusal
 * of any page is the answer.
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
     * @return PendingCall<ProgramList>
     */
    public function askPrograms(): PendingCall
    {
        return $this->pool->listPrograms(type: ProgramType::ClassValue);
    }

    /**
     * Every program the person can come to.
     *
     * @param  ?PendingCall<ProgramList>  $first  The first page, asked ({@see askPrograms()}); null to read it here.
     * @return list<Program>|Refusal
     */
    public function programs(?PendingCall $first = null): array|Refusal
    {
        $programs = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listPrograms(type: ProgramType::ClassValue, cursor: $cursor)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $programs = [...$programs, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $programs;
    }
}
