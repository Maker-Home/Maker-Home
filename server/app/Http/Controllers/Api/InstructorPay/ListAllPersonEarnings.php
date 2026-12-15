<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListAllPersonEarningsRequest;
use App\Http\Resources\InstructorPay\PersonEarningList;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\InstructorPay\PersonEarningResources;
use App\Support\Refusal;

/**
 * List what instructors earned (docs/design.md INS-4, INS-5): every line, the oldest first, with what it
 * was worked from and whether it waits for approval, for one instructor, one session or one status where
 * asked. The treasurer's page of instructor pay reads it, and the task opens it. Given to a role that sees money; a person reads their own through their own list.
 */
final readonly class ListAllPersonEarnings
{
    /**
     * @param  PersonEarningReader  $reader  The lines.
     * @param  PersonEarningResources  $resources  The answer for each.
     */
    public function __construct(
        private PersonEarningReader $reader,
        private PersonEarningResources $resources,
    ) {}

    /**
     * One page of the lines.
     *
     * @param  ListAllPersonEarningsRequest  $request  The filters and the page.
     * @return PersonEarningList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAllPersonEarningsRequest $request): PersonEarningList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->sessionId(), $request->status(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PersonEarningList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
