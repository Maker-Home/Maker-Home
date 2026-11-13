<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\DB;

/**
 * A one-off script for the tests of the command line's actor: it makes one audited thing of the name it
 * is given, as a script that writes a record would.
 */
#[Signature('mh:oneoff:sample-record {name : The new thing\'s name}')]
#[Description('Make one sample thing')]
final class SampleRecordOneOff extends OneOffCommand
{
    /**
     * Show the one thing it would make and make it when told to.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $name = $this->argument('name');
        $name = is_string($name) ? $name : '';
        if ($this->confirmChanges($run, ['Thing'], [[$name]])) {
            DB::transaction(static fn (): AuditedThing => Things::create(['name' => $name]));
        }

        return self::SUCCESS;
    }
}
