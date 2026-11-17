<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\RecurringItems\RecurringItemList;
use App\Models\People\Person;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItemReader;
use App\Support\Items\RecurringItemFilter;
use App\Support\Refusal;

/**
 * List the holdings of extra items a person holds, and those they are billed for (docs/design.md SVC-2,
 * SVC-4, SVC-8, POR-6): every one, ended ones included, the oldest first, with where each stands today,
 * its unit and its last paid day. A member reads their own, and the person who pays for them theirs; who
 * else may is the permission function's (PRM-15). A holding whose holder the caller may not see is left
 * out. A person the caller may not be given is answered not found, as an id that names
 * nobody (R129).
 */
final readonly class ListPersonRecurringItems
{
    /**
     * @param  RecurringItemReader  $reader  The holdings.
     * @param  RecurringItemAnswers  $answers  The answer for each.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private RecurringItemAnswers $answers,
    ) {}

    /**
     * One page of the person's holdings.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return RecurringItemList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): RecurringItemList|Refusal
    {
        $page = $this->reader->page(new RecurringItemFilter(holderOrPayerKey: $personId->id), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new RecurringItemList($this->answers->holdings($page->items), $page->nextCursor);
    }
}
