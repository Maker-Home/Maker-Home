<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\People\Person;
use App\Services\Items\PersonRecurringItemsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the recurring items a person holds, and those they are billed for (SVC-2,
 * SVC-4, SVC-8, POR-6): every one, ended ones included, the oldest first, with where each stands today,
 * its unit and its last paid day. A member reads their own, and the person who pays for them theirs; who
 * else may is the permission function's (PRM-15). A holding whose holder the caller may not see is left
 * out. A person the caller may not be given is refused, as an id that names nobody is (SEC-10).
 */
final readonly class ListPersonRecurringItems
{
    /**
     * @param  PersonRecurringItemsInclude  $holdings  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonRecurringItemsInclude $holdings) {}

    /**
     * One page of the person's holdings.
     *
     * @return Page<RecurringItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->holdings->page($personId, $request->page());
    }
}
