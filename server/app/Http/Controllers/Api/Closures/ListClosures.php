<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Closures\ClosureList;
use App\Services\Closures\ClosureAnswers;
use App\Services\Closures\ClosureBook;
use App\Support\Refusal;

/**
 * List the closures (docs/design.md EVT-27), newest first.
 */
final readonly class ListClosures
{
    /**
     * @param  ClosureBook  $closures  The closures.
     * @param  ClosureAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ClosureBook $closures,
        private ClosureAnswers $answers,
    ) {}

    /**
     * One page of the closures.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ClosureList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ClosureList|Refusal
    {
        $page = $this->closures->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClosureList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
