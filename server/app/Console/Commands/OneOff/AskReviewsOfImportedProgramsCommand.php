<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Models\Programs\Program;
use App\Services\Imports\ImportedProgramReviews;
use App\Services\Programs\Programs;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Has the sessiones of each program an import made ask their attendees for a review (docs/design.md EVT-47,
 * MIG-6): a program asks from the day it is made, and one the import made before that does not, until this
 * is run. It is run by a person, once, after the import.
 *
 * Which programs: each in use that a live link of type `program` from any source leads to
 * ({@see ImportedProgramReviews}). One that asks already, or follows the organization's setting, is listed as
 * unchanged. Each other is turned on
 * through the ordinary change of a program, which records and announces it as any change does. Nothing is
 * read from a source.
 *
 * It prints one line a program left unchanged, by name and id, a table of those it turns on, and ends with
 * the counts.
 *
 *     mh oneoff ask-reviews-of-imported-programs
 *         What would be turned on
 *     mh oneoff ask-reviews-of-imported-programs --dry-run=no --for=<person id>
 *         Turn them on
 */
#[Signature('mh:oneoff:ask-reviews-of-imported-programs')]
#[Description('Have the classes of each program an import made ask their attendees for a review')]
final class AskReviewsOfImportedProgramsCommand extends OneOffCommand
{
    /**
     * Artisan makes every command when it starts, before a run is asked for, and the programs part's
     * services need the master key, so they are made when the script runs, as
     * {@see RefreshImportedProgramDescriptionsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Find the programs an import made that do not ask for reviews and, when told to, turn it on.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $unchanged = 0;
        $writes = [];
        foreach ($this->container->make(ImportedProgramReviews::class)->of() as $program) {
            if ($program->reviews_asked !== false) {
                $unchanged++;
                $this->line("{$program->name} ({$program->public_id}): unchanged, it asks for reviews already.");
            } else {
                $writes[] = $program;
            }
        }

        $rows = array_map(static fn (Program $program): array => [$program->name, $program->public_id], $writes);
        if (! $this->confirmChanges($run, ['Program', 'Id'], $rows)) {
            $this->countLine(count($writes), $unchanged, true);

            return self::SUCCESS;
        }

        $programs = $this->container->make(Programs::class);
        $written = 0;
        foreach ($writes as $program) {
            $changed = $programs->change($program, new ProgramChange(null, null, null, false, null, false, null, null, reviewsAsked: true, reviewsAskedSent: true));
            if ($changed instanceof Refusal) {
                $this->error("Stopped at {$program->name} ({$program->public_id}): ".$changed->message);
                $this->countLine($written, $unchanged, false);
                $this->error('Nothing more was written.');

                return self::FAILURE;
            }
            $written++;
        }
        $this->countLine($written, $unchanged, false);

        return self::SUCCESS;
    }

    /**
     * Print the counts of the run.
     *
     * @param  int  $turnedOn  How many programs are, or would be, turned on.
     * @param  int  $unchanged  How many ask already.
     * @param  bool  $wouldBe  Whether nothing was written, so the first count is of what would be.
     */
    private function countLine(int $turnedOn, int $unchanged, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To turn on ' : 'Turned on ').$turnedOn.", unchanged {$unchanged}.");
    }
}
