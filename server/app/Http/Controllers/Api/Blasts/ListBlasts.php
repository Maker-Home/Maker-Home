<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Requests\Blasts\ListBlastsRequest;
use App\Http\Resources\Blasts\Blast;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastBook;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the blasts, the newest first, of one status where one is asked (docs/design.md MSG-4): the admins'
 * table of blasts, each with its status and its results now. A row leaves out the blast's lists and its
 * shared places, which its read gives.
 */
final readonly class ListBlasts
{
    /**
     * @param  BlastBook  $blasts  The blasts.
     * @param  BlastAnswers  $answers  The answer for each.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastAnswers $answers,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListBlastsRequest  $request  The filter and the page.
     * @return Page<Blast>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListBlastsRequest $request): Page|Refusal
    {
        $page = $this->blasts->page($request->page(), $request->status());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->rows($page->items, Caller::of($request)), $page->nextCursor);
    }
}
