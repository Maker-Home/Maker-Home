<?php

declare(strict_types=1);

namespace App\Console\Commands\Seams;

use App\Support\Seams\WaitingSeams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh seams waiting`: each seam still answered by its default, and each type of line, reason for a hold,
 * type of link and task list that no part has registered ({@see WaitingSeams}), so a part that never bound its
 * class, or bound it under another contract, is seen. It changes nothing, so it names nobody, and it exits
 * with a failure while anything waits, so an update or a monitor can run it. With `--once-whole` it checks
 * only once the phase is declared whole, and otherwise says so and succeeds: `mh update` runs it so.
 *
 *     mh seams waiting
 *     mh seams waiting --once-whole
 */
#[Signature('mh:seams:waiting {--once-whole : Check only once the phase is declared whole}')]
#[Description('Show each seam still at its default and each registration still missing')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     *
     * @param  WaitingSeams  $seams  What still waits.
     */
    public function handle(WaitingSeams $seams): int
    {
        if ($this->option('once-whole') === true && ! $seams->phaseWhole()) {
            $this->line('The phase is not declared whole yet, so no seam is checked.');

            return self::SUCCESS;
        }
        $waiting = $seams->waiting();
        foreach ($waiting as $line) {
            $this->line($line);
        }
        if ($waiting === []) {
            $this->line('Every seam is fulfilled and nothing is missing.');

            return self::SUCCESS;
        }
        $this->error(count($waiting).' thing(s) still wait for the part that fulfils them.');

        return self::FAILURE;
    }
}
