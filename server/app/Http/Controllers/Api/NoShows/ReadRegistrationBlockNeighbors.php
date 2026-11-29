<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\ReadRegistrationBlockNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\NoShows\RegistrationBlock;
use App\Services\NoShows\RegistrationBlockAnswers;
use App\Services\NoShows\RegistrationBlockRecords;
use App\Services\NoShows\RegistrationBlockTerms;
use App\Support\Api\Caller;

/**
 * Read where a block from registering stands in the list of blocks (docs/design.md ADM-1, EVT-21): the blocks
 * before and after it under the list's own filters, the newest made first, its place and the total, so that a
 * block's page can step through the list it was opened from. Each neighbor is named by what the list's row
 * shows of it: its person's name and the missed class that called for it, as `<their name>, Laser basics`.
 * The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see RegistrationBlockRecords::neighbors()}), which holds the list's sight: a block whose person the caller
 * may not name is never a neighbor and never counted. The block the path names is refused as reading it
 * refuses it, before anything of the list is read, and as an id that names nothing is (R129). A block the
 * filters do not keep now holds its place.
 */
final readonly class ReadRegistrationBlockNeighbors
{
    /**
     * @param  RegistrationBlockRecords  $records  The list.
     * @param  RegistrationBlockAnswers  $answers  A neighbor as the list's row reads it.
     * @param  RegistrationBlockTerms  $terms  The moment the statuses are read at.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private RegistrationBlockAnswers $answers,
        private RegistrationBlockTerms $terms,
    ) {}

    /**
     * The block's place.
     *
     * @param  ReadRegistrationBlockNeighborsRequest  $request  The list's filters.
     * @param  RegistrationBlock  $registrationBlockId  The block the path named.
     */
    public function __invoke(ReadRegistrationBlockNeighborsRequest $request, RegistrationBlock $registrationBlockId): ListNeighbors
    {
        $neighbors = $this->records->neighbors($request->statuses(), $request->personId(), $this->terms->now(), Caller::of($request), $registrationBlockId);
        // The two neighbors are read as the list's rows are, together.
        $names = [];
        $beside = array_values(array_filter([$neighbors->previous, $neighbors->next]));
        foreach (array_map(null, $beside, $this->answers->of($beside)) as [$block, $answer]) {
            if ($block instanceof RegistrationBlock && $answer !== null) {
                $names[$block->id] = $answer->person->name.', '.$answer->registration->eventTitle;
            }
        }

        return ListNeighbors::of($neighbors->map(static fn (RegistrationBlock $block): ListNeighbor => new ListNeighbor($block->publicId(), $names[$block->id])));
    }
}
