<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Services\Search\SearchCopy;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh search rebuild [group]`: fit each group's collection, write every one of its documents again from
 * its records and remove what has no record (docs/design.md ADM-13), then say for each group the
 * documents written, removed and failed. A rebuild of every group then removes the engine's collections of
 * this system that no group declares, a group renamed or taken away, and says how many. It writes no
 * record. It fails when the engine cannot answer, when
 * another run is at work, or when a document was refused.
 *
 *     mh search rebuild
 *     mh search rebuild people
 */
#[Signature('mh:search:rebuild
    {group? : One group\'s key, such as people; every group when left out}')]
#[Description('Write the search engine\'s copy again from the records, and say what was written, removed and failed')]
final class RebuildCommand extends SearchCommand
{
    /**
     * Rebuild.
     *
     * @param  SearchCopy  $copy  Keeps the copy.
     */
    public function handle(SearchCopy $copy): int
    {
        $named = $this->argument('group');
        $group = null;
        if (is_string($named)) {
            $group = SearchGroup::tryFrom($named);
            if ($group === null) {
                $this->error("There is no search group {$named}. The groups are: ".implode(', ', array_map(static fn (SearchGroup $one): string => $one->value, SearchGroup::cases())).'.');

                return self::FAILURE;
            }
        }
        $outcomes = $copy->rebuild($group);
        if ($outcomes instanceof Refusal) {
            $this->error($outcomes->message);

            return self::FAILURE;
        }
        if ($outcomes === null) {
            $this->error('Another run is bringing the search copy in step now. Try again when it ends.');

            return self::FAILURE;
        }
        $this->report($outcomes);
        if ($group === null) {
            $removed = $copy->removeUndeclared();
            if ($removed instanceof Refusal) {
                $this->error($removed->message);

                return self::FAILURE;
            }
            $this->line("{$removed} collection(s) that no group declares removed.");
        }

        return self::anyFailed($outcomes) ? self::FAILURE : self::SUCCESS;
    }
}
