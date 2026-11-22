<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\ListManagedEventsRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventLists;
use App\Services\Lists\DayRanges;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List every event, drafts and private ones included (docs/design.md ADM-1, EVT-26): by its first meeting,
 * those with none last, searched by name and filtered by state, audience, a span of days, category, course,
 * area and run.
 */
final readonly class ListManagedEvents
{
    /**
     * @param  EventLists  $lists  The list.
     * @param  EventAnswers  $answers  The answer for each.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private EventLists $lists,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListManagedEventsRequest  $request  The search, the filters and the page.
     * @return Page<ManagedEvent>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListManagedEventsRequest $request): Page|Refusal
    {
        $page = $this->lists->managed($request->filter($this->ranges), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $caller = Caller::of($request);

        return new Page($this->answers->managed($page->items, $this->audiences->viewerOf($caller), $caller, rows: true), $page->nextCursor);
    }
}
