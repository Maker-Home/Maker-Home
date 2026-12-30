<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Models\Programs\Program;
use App\Services\Imports\EventImportSources;
use App\Services\Imports\UnlinkedEventPrograms;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Links each program of type Event the import's sessions belong to that no link of the source names, so the
 * import follows the source for it (MIG-2, MIG-6).
 *
 * The import follows a program of type Event it made by the link of type `program` from the source's title,
 * and a program of type Event with no such link, every session of which the import brought, is followed by
 * no run. Which programs: each program of type Event in use that no live link of type `program` from the
 * source leads to, that has at least one session, and every session of which a live link of type `event`
 * from the source leads to ({@see UnlinkedEventPrograms}). Each is linked from its name, compared as titles
 * are, with no digest kept, so the next run of the import writes the source's facts to it whole. One of
 * whose sessions no link of the source leads to, one with no session, and one whose name the source's link
 * already leads from to another program are listed and left, each with why. One source at a time: where one
 * import source in use reads events it is the one read; where several are, the script refuses and lists
 * them unless `--source` names one by its plugin id. It prints one line a program left, by name and id, the
 * table of the programs it links, and ends with the counts.
 *
 *     mh oneoff link-imported-event-programs
 *         What would be linked
 *     mh oneoff link-imported-event-programs --source=<plugin id> --dry-run=no --for=<person id>
 *         Link them
 */
#[Signature('mh:oneoff:link-imported-event-programs {--source= : The plugin id of the import source, needed where several are in use}')]
#[Description('Link each program of type Event the import\'s sessions belong to, so the import follows the source for it')]
final class LinkImportedEventProgramsCommand extends OneOffCommand
{
    /** The words of each outcome, in the order the counts are printed. */
    private const array WORDS = [
        UnlinkedEventPrograms::LINK => 'linked',
        UnlinkedEventPrograms::UNLINKED_SESSION => 'left as it is, one of its sessions is not the import\'s',
        UnlinkedEventPrograms::NO_SESSION => 'left as it is, it has no session',
        UnlinkedEventPrograms::NAME_TAKEN => 'left as it is, the source\'s link from its name leads to another program',
    ];

    /**
     * Artisan makes every command when it starts, before a run is asked for, and the import part's services
     * need the master key, so they are made from the container when the script runs.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Find the source and the programs to link, and, when told to, link them.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $option = $this->option('source');
        $plugin = $this->container->make(EventImportSources::class)->choose(is_string($option) ? $option : '');
        if (is_string($plugin)) {
            $this->error($plugin.' Nothing was done.');

            return self::FAILURE;
        }
        $this->line("Source: {$plugin->name()} ({$plugin->id->value})");
        $pluginId = (int) $plugin->recordId;

        $programs = $this->container->make(UnlinkedEventPrograms::class);
        $counts = array_fill_keys(array_keys(self::WORDS), 0);
        $toLink = [];
        foreach ($programs->list($pluginId) as $found) {
            $program = $found['program'];
            $counts[$found['outcome']]++;
            if ($found['outcome'] === UnlinkedEventPrograms::LINK) {
                $toLink[] = $program;
            } else {
                $this->line("{$program->name} ({$program->public_id}): ".self::WORDS[$found['outcome']].'.');
            }
        }

        $rows = array_map(static fn (Program $program): array => [$program->name, $program->public_id], $toLink);
        if (! $this->confirmChanges($run, ['Program', 'Id'], $rows)) {
            $this->countLine($counts, true);

            return self::SUCCESS;
        }
        foreach ($toLink as $program) {
            $programs->link($pluginId, $program);
        }
        $this->countLine($counts, false);

        return self::SUCCESS;
    }

    /**
     * Print the counts of the run.
     *
     * @param  array<string, int>  $counts  How many programs of each outcome.
     * @param  bool  $wouldBe  Whether nothing was written, so the count of links is of what would be linked.
     */
    private function countLine(array $counts, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To link ' : 'Linked ').$counts[UnlinkedEventPrograms::LINK]
            .", a session not the import's {$counts[UnlinkedEventPrograms::UNLINKED_SESSION]}"
            .", no session {$counts[UnlinkedEventPrograms::NO_SESSION]}"
            .", name linked to another program {$counts[UnlinkedEventPrograms::NAME_TAKEN]}.");
    }
}
