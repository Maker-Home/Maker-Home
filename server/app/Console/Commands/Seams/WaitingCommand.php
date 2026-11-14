<?php

declare(strict_types=1);

namespace App\Console\Commands\Seams;

use App\Support\Seams\WaitingSeams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh seams waiting`: each seam still answered by its default and each registry with nothing in it, so
 * a part that never bound its class, or bound it under another contract, is seen. It changes nothing, so
 * it names nobody, and it exits with a failure while anything waits, so an update or a monitor can run it.
 *
 *     mh seams waiting
 */
#[Signature('mh:seams:waiting')]
#[Description('Show each seam still at its default and each registry with nothing in it')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     *
     * @param  WaitingSeams  $seams  What still waits.
     */
    public function handle(WaitingSeams $seams): int
    {
        $waiting = $seams->waiting();
        foreach ($waiting as $line) {
            $this->line($line);
        }
        if ($waiting === []) {
            $this->line('Every seam is fulfilled and every registry holds an entry.');

            return self::SUCCESS;
        }
        $this->error(count($waiting).' seam(s) or registries still wait for the part that fulfils them.');

        return self::FAILURE;
    }
}
