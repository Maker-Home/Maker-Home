<?php

declare(strict_types=1);

namespace App\Jobs\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Search\SearchCopy;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Rebuilds the search copy from the records, as an admin ordered it (docs/design.md ADM-13, R602): fits
 * each group's collection, writes every one of its documents again and removes what has no record, under
 * the claim on the copy, and for every group removes the collections no group declares, as `mh search
 * rebuild` does. It carries the group's key alone, never a value. A
 * run that meets the claim held by another does nothing, since that run brings the copy in step. An
 * engine that cannot answer fails the try, which the queue tries again.
 */
final class RebuildSearch extends QueuedJob
{
    /**
     * @param  ?string  $group  The group's key; null for every group.
     */
    public function __construct(
        public readonly ?string $group,
    ) {}

    /**
     * Rebuild.
     *
     * @param  SearchCopy  $copy  Keeps the copy.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \RuntimeException When the engine cannot answer now, so the queue tries again.
     */
    public function handle(SearchCopy $copy, LoggerInterface $log): void
    {
        $group = $this->group === null ? null : SearchGroup::tryFrom($this->group);
        if ($this->group !== null && $group === null) {
            return;
        }
        $outcomes = $copy->rebuild($group);
        if ($outcomes instanceof Refusal) {
            throw new \RuntimeException("The search copy could not be rebuilt: {$outcomes->message}");
        }
        foreach ($outcomes ?? [] as $outcome) {
            $log->info('The search copy of a group was rebuilt', ['group' => $outcome->group->value, 'written' => $outcome->written, 'removed' => $outcome->removed, 'failed' => $outcome->failed]);
        }
        if ($outcomes !== null && $group === null) {
            $removed = $copy->removeUndeclared();
            if ($removed instanceof Refusal) {
                throw new \RuntimeException("The search copy's old collections could not be removed: {$removed->message}");
            }
            $log->info('The collections of search that no group declares were removed', ['removed' => $removed]);
        }
    }
}
