<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\ServiceHoldings\ServiceHoldingList;
use App\Models\People\Person;
use App\Services\Services\ServiceHoldingAnswers;
use App\Services\Services\ServiceHoldingReader;
use App\Support\Refusal;
use App\Support\Services\ServiceHoldingFilter;

/**
 * List the holdings of extra services a person holds (docs/design.md SVC-2, SVC-4, SVC-8, POR-6): every
 * one, ended ones included, the oldest first, with where each stands today, its unit and its last paid
 * day. A member reads their own, and the person who pays for them theirs; who else may is the permission
 * function's (PRM-15). A person the caller may not be given is answered not found, as an id that names
 * nobody (R129).
 */
final readonly class ListPersonServiceHoldings
{
    /**
     * @param  ServiceHoldingReader  $reader  The holdings.
     * @param  ServiceHoldingAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ServiceHoldingReader $reader,
        private ServiceHoldingAnswers $answers,
    ) {}

    /**
     * One page of the person's holdings.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return ServiceHoldingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): ServiceHoldingList|Refusal
    {
        $page = $this->reader->page(new ServiceHoldingFilter(holderKey: $personId->id), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceHoldingList($this->answers->holdings($page->items), $page->nextCursor);
    }
}
