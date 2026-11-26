<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\NoShows\ListRegistrationBlocksRequest;
use App\Http\Resources\NoShows\RegistrationBlock;
use App\Services\NoShows\RegistrationBlockAnswers;
use App\Services\NoShows\RegistrationBlockRecords;
use App\Services\NoShows\RegistrationBlockTerms;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the blocks from registering that missed classes called for (docs/design.md EVT-21), the newest made
 * first: every one, or those of some statuses, or one person's. A block is its person's record: one whose
 * person the caller may not name is on no page, and is left out before the page is cut, so neither a count
 * nor an empty page tells of it (SEC-10, R129).
 */
final readonly class ListRegistrationBlocks
{
    /**
     * @param  RegistrationBlockRecords  $records  The blocks.
     * @param  RegistrationBlockAnswers  $answers  The answer for each.
     * @param  RegistrationBlockTerms  $terms  The moment the statuses are read at.
     * @param  PersonRecords  $people  The person asked for.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private RegistrationBlockAnswers $answers,
        private RegistrationBlockTerms $terms,
        private PersonRecords $people,
    ) {}

    /**
     * One page of the blocks.
     *
     * @param  ListRegistrationBlocksRequest  $request  The filters and the page.
     * @return Page<RegistrationBlock>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListRegistrationBlocksRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $personKey = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $person = $this->people->find($personId);
            if ($person === null) {
                return Page::empty($request->page());
            }
            $personKey = $person->id;
        }
        $page = $this->records->page($request->statuses(), $personKey, $this->terms->now(), $request->page(), $caller);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->answers->of($page->items));
    }
}
