<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Services\Search\SearchCopy;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * `mh search status`: whether the search engine answers and, for each group, its documents against its
 * records (docs/design.md ADM-13). It changes nothing. It fails where search is not set up, naming the
 * variable to set, while the engine does not answer, and while any group's copy differs from its records,
 * so `mh update` and a monitor can run it.
 *
 *     mh search status
 */
#[Signature('mh:search:status')]
#[Description('Say whether search answers, and how each group\'s index stands against its records')]
final class StatusCommand extends SearchCommand
{
    /**
     * Compare.
     *
     * @param  SearchCopy  $copy  Compares the copy.
     */
    public function handle(SearchCopy $copy): int
    {
        $answers = $copy->checkAvailable();
        if ($answers instanceof Refusal) {
            $this->error($answers->message);

            return self::FAILURE;
        }
        $this->line('The search engine answers.');
        $outcomes = $copy->compare();
        if ($outcomes instanceof Refusal) {
            $this->error($outcomes->message);

            return self::FAILURE;
        }
        if ($outcomes === []) {
            $this->line('No part offers anything to search yet.');

            return self::SUCCESS;
        }
        $differ = false;
        foreach ($outcomes as $outcome) {
            $line = "{$outcome->group->value}: {$outcome->held} documents for {$outcome->records} records";
            if ($outcome->differed()) {
                $differ = true;
                $line .= ", {$outcome->missing} missing, {$outcome->different} out of date, {$outcome->extra} for no record";
            }
            $this->line($line.'.');
        }
        if ($differ) {
            $this->error('The copy is not in step with the records. Run mh search catch-up, or wait for the hourly one.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
