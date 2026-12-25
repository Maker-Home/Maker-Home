<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Closures\ClosureList;
use App\Services\Closures\ClosureRepository;
use App\Services\Closures\ClosureResources;
use App\Support\Refusal;

/**
 * List the closures (EVT-27), newest first.
 *
 * Each is answered as readClosure answers it: its period, why, its announcements and where it stands,
 * worked out at each read.
 */
final readonly class ListClosures
{
    /**
     * @param  ClosureRepository  $closures  The closures.
     * @param  ClosureResources  $resources  The answer for each.
     */
    public function __construct(
        private ClosureRepository $closures,
        private ClosureResources $resources,
    ) {}

    /**
     * One page of the closures.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ClosureList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ClosureList|Refusal
    {
        $page = $this->closures->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClosureList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
