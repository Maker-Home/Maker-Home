<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Contracts\Events\AreaRepository;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reference;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the areas an event can be held in (docs/design.md EVT-25, R410, PRM-3): for whoever manages events,
 * who need not be able to see areas. A client's form that schedules an event or moves one calls it as the
 * form is drawn, and so does the form of a class suggestion, which names an area, for a member in good
 * standing (EVT-17). Every area that is not retired, in service or not, by name then id, each with its id and
 * its name and nothing else of it: the tree, the marks, the hardware and the stewards stay with the
 * permissions of access.
 */
final readonly class ListEventAreas
{
    /**
     * @param  AreaRepository  $areas  The areas, as the events part reads them.
     */
    public function __construct(
        private AreaRepository $areas,
    ) {}

    /**
     * One page of the areas.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Reference>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        return $this->areas->listOffered($request->page());
    }
}
