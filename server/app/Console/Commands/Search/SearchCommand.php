<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Support\Search\SearchCopyOutcome;
use Illuminate\Console\Command;

/**
 * What the search part's commands share (docs/design.md ADM-13): one line for each group's run.
 */
abstract class SearchCommand extends Command
{
    /**
     * Print what a run did, one line for each group.
     *
     * @param  list<SearchCopyOutcome>  $outcomes  The groups' outcomes.
     */
    protected function report(array $outcomes): void
    {
        if ($outcomes === []) {
            $this->line('No part offers anything to search yet.');

            return;
        }
        foreach ($outcomes as $outcome) {
            $this->line("{$outcome->group->value}: {$outcome->written} written, {$outcome->removed} removed, {$outcome->failed} failed.");
        }
    }

    /**
     * Whether any document of a run failed.
     *
     * @param  list<SearchCopyOutcome>  $outcomes  The groups' outcomes.
     */
    protected static function anyFailed(array $outcomes): bool
    {
        return array_filter($outcomes, static fn (SearchCopyOutcome $outcome): bool => $outcome->failed > 0) !== [];
    }
}
