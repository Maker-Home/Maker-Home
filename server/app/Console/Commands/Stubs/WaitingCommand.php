<?php

declare(strict_types=1);

namespace App\Console\Commands\Stubs;

use App\Support\Stubs\WaitingStubs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh stubs waiting`: each contract still answered by its stub, and each type of line, reason for a hold,
 * type of link and task list that no part has registered ({@see WaitingStubs}), so a part that never bound
 * its class, or bound it under another contract, is seen.
 *
 * It changes nothing, so it names nobody, and it exits with a failure while anything waits, so an update
 * or a monitor can run it. With `--once-whole` it checks only once the phase is declared whole, and
 * otherwise says so and succeeds: `mh update` runs it so. The whole of what it reads, each type of purchase
 * that no part sells among them, is the header of {@see WaitingStubs}.
 *
 *     mh stubs waiting
 *     mh stubs waiting --once-whole
 */
#[Signature('mh:stubs:waiting {--once-whole : Check only once the phase is declared whole}')]
#[Description('Show each contract still at its stub and each registration still missing')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     */
    public function handle(WaitingStubs $stubs): int
    {
        if ($this->option('once-whole') === true && ! $stubs->phaseWhole()) {
            $this->line('The phase is not declared whole yet, so no stub is checked.');

            return self::SUCCESS;
        }
        $waiting = $stubs->waiting();
        foreach ($waiting as $line) {
            $this->line($line);
        }
        if ($waiting === []) {
            $this->line('No contract is at its stub and nothing is missing.');

            return self::SUCCESS;
        }
        $this->error(count($waiting).' thing(s) still wait for the part that fulfils them.');

        return self::FAILURE;
    }
}
