<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\ListRegistrationBlocksRequest;
use App\Http\Resources\NoShows\RegistrationBlock;
use App\Services\NoShows\RegistrationBlockRecords;
use App\Services\NoShows\RegistrationBlockResources;
use App\Services\NoShows\RegistrationBlockTerms;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the blocks from registering that missed sessions called for (docs/design.md EVT-21), the newest made
 * first: every one, or those of some statuses, or one person's. A block is read by the list's own
 * permission, whoever its person is. The list is read from the one query a block's place in it is
 * read from too ({@see RegistrationBlockRecords::page()}).
 */
final readonly class ListRegistrationBlocks
{
    /**
     * @param  RegistrationBlockRecords  $records  The blocks.
     * @param  RegistrationBlockResources  $resources  The answer for each.
     * @param  RegistrationBlockTerms  $terms  The moment the statuses are read at.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private RegistrationBlockResources $resources,
        private RegistrationBlockTerms $terms,
    ) {}

    /**
     * One page of the blocks.
     *
     * @param  ListRegistrationBlocksRequest  $request  The filters and the page.
     * @return Page<RegistrationBlock>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListRegistrationBlocksRequest $request): Page|Refusal
    {
        $page = $this->records->page($request->statuses(), $request->personId(), $this->terms->now(), $request->page(), Caller::of($request));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->of($page->items));
    }
}
