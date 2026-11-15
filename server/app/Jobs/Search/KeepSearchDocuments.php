<?php

declare(strict_types=1);

namespace App\Jobs\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Search\SearchCopy;
use App\Support\Refusal;

/**
 * Writes the documents of records a change touched as they should be now, and removes those that should
 * have none (docs/design.md ADM-13, D212): pushed in the change's own transaction by the search part's
 * listener to changed records, so the job exists if and only if the change did, and no call to the
 * engine is made inside a transaction. It carries the groups and the records' ids, never a value. Run
 * twice it leaves what one run would. An engine that cannot take them now fails the try, which the queue
 * tries again; one that fails for good is left to the catch-up.
 */
final class KeepSearchDocuments extends QueuedJob
{
    /**
     * @param  array<string, list<string>>  $ids  The records' public ids, by their group's key.
     */
    public function __construct(
        public readonly array $ids,
    ) {}

    /**
     * Write and remove them.
     *
     * @param  SearchCopy  $copy  Keeps the copy.
     *
     * @throws \RuntimeException When the engine cannot take them now, so the queue tries again.
     */
    public function handle(SearchCopy $copy): void
    {
        foreach ($this->ids as $key => $ids) {
            $group = SearchGroup::tryFrom((string) $key);
            if ($group === null) {
                continue;
            }
            $kept = $copy->keep($group, $ids);
            if ($kept instanceof Refusal) {
                throw new \RuntimeException("The search engine could not take the documents of the group {$group->value} now: {$kept->message}");
            }
        }
    }
}
