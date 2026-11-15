<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Services\Search\SearchCopy;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh search catch-up`: run the hourly catch-up of search now (docs/design.md ADM-13): write what is
 * missing or changed and remove what has no record, then say for each group the documents written,
 * removed and failed. It writes no record. It fails when the engine cannot answer, when another run is at
 * work, or when a document was refused.
 *
 *     mh search catch-up
 */
#[Signature('mh:search:catch-up')]
#[Description('Bring the search engine\'s copy in step with the records now')]
final class CatchUpCommand extends SearchCommand
{
    /**
     * Catch up.
     *
     * @param  SearchCopy  $copy  Keeps the copy.
     */
    public function handle(SearchCopy $copy): int
    {
        $outcomes = $copy->catchUp();
        if ($outcomes instanceof Refusal) {
            $this->error($outcomes->message);

            return self::FAILURE;
        }
        if ($outcomes === null) {
            $this->error('Another run is bringing the search copy in step now. Try again when it ends.');

            return self::FAILURE;
        }
        $this->report($outcomes);

        return self::anyFailed($outcomes) ? self::FAILURE : self::SUCCESS;
    }
}
