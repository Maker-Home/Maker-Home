<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\ActorContext;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\DB;

/**
 * A one-off script for the tests of the command line's actor that ignores the dry run: it says who is
 * acting and then tries to make its thing whatever the run says, so the test can see that a dry run is
 * stopped by having nobody acting, and not only by the script's own good manners.
 */
#[Signature('mh:oneoff:heedless-record {name : The new thing\'s name}')]
#[Description('Try to make one sample thing, dry run or not')]
final class HeedlessRecordOneOff extends OneOffCommand
{
    /**
     * Say who is acting, then try the save and say how it went.
     *
     * @param  OneOffRun  $run  The run, which this script does not heed.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $name = $this->argument('name');
        $name = is_string($name) ? $name : '';
        $actor = $this->laravel->make(ActorContext::class)->current();
        $this->line('Acting: '.($actor === null ? 'nobody' : $actor->kind->value));
        try {
            DB::transaction(static fn (): AuditedThing => Things::create(['name' => $name]));
            $this->line('Saved.');
        } catch (AuditPathViolation $refusal) {
            $this->line('Refused: '.$refusal->getMessage());
        }

        return self::SUCCESS;
    }
}
