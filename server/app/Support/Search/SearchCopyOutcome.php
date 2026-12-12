<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchConfigureResult;

/**
 * How one group's copy at the engine stood against its records, and what a run did to it (docs/design.md
 * ADM-13): the records that should have a document and the documents held when the run began, how many
 * documents were missing, different or held for no record, and how many the run wrote, removed and could
 * not write. A comparison that writes nothing writes, removes and fails none.
 */
final readonly class SearchCopyOutcome
{
    /**
     * @param  SearchGroup  $group  The group.
     * @param  ?SearchConfigureResult  $fit  What fitting the collection did; null where it was not fitted.
     * @param  int  $records  The records that should have a document.
     * @param  int  $held  The documents the engine held.
     * @param  int  $missing  Records whose document was not held.
     * @param  int  $different  Documents held that differ from the one the record gives now.
     * @param  int  $extra  Documents held for no record that should have one.
     * @param  int  $written  Documents written.
     * @param  int  $removed  Documents removed.
     * @param  int  $failed  Documents the engine refused.
     */
    public function __construct(
        public SearchGroup $group,
        public ?SearchConfigureResult $fit,
        public int $records,
        public int $held,
        public int $missing,
        public int $different,
        public int $extra,
        public int $written = 0,
        public int $removed = 0,
        public int $failed = 0,
    ) {}

    /**
     * Whether the copy differed from its records when the run began.
     */
    public function differed(): bool
    {
        return $this->missing + $this->different + $this->extra > 0;
    }
}
