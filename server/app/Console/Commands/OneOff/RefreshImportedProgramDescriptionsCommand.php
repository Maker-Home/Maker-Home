<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportType;
use App\Http\Requests\Programs\ProgramFields;
use App\Models\Programs\Program;
use App\Services\Imports\ImportedProgramDescriptions;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginRegistry;
use App\Services\Programs\Programs;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Container\Container;

/**
 * Brings the description of each program an import made up to what its source holds now (docs/design.md
 * MIG-6, MIG-25, EVT-1, CNT-7): a program is written once, so one the import made before the source's
 * descriptions were read as Markdown keeps the text it was made with, until this is run. It is run by a
 * person, once, after the import.
 *
 * Which programs: each in use that a live link of type `program` from the source leads to
 * ({@see ImportedProgramDescriptions}). One whose description a person has changed since the import made
 * it is left as it is and listed as such. For each other, the source's events that are classes of it are
 * read in full by their ids, as the import reads an event in full, and the description of the one with the
 * latest start the source gives is the program's new description, its lines ended by a line feed and
 * trimmed as the import keeps one. Where it is the program's already, the program is listed as unchanged. One
 * the source gives none of the sessions of is listed as not read, and a description over a program's limit or
 * holding a character a description does not take is listed as refused and not written. Each other program
 * is written through the ordinary change of a program, which announces it as any change does.
 *
 * One source at a time: where one import source is in use it is the one read; where several are, the
 * script refuses and lists them unless `--source` names one by its plugin id. A read the source refuses
 * as unavailable, as one over its limit of requests is, is read again after a wait, saying so on the
 * terminal ({@see ImportedProgramDescriptions::read()}); any other refusal, or one past the last try, stops
 * the run before anything is written.
 *
 * It prints one line a program, by name and id, saying what is or would be done, and ends with the counts.
 *
 *     mh oneoff refresh-imported-program-descriptions
 *         What would be written
 *     mh oneoff refresh-imported-program-descriptions --source=<plugin id> --dry-run=no --for=<person id>
 *         Write them
 */
#[Signature('mh:oneoff:refresh-imported-program-descriptions {--source= : The plugin id of the import source, needed where several are in use}')]
#[Description('Bring the description of each program an import made up to what its source holds now')]
final class RefreshImportedProgramDescriptionsCommand extends OneOffCommand
{
    /** What is done with a program whose description is written. */
    private const string WRITE = 'write';

    /** What is done with a program whose description a person changed. */
    private const string CHANGED = 'changedByPerson';

    /** What is done with a program whose description is the source's already. */
    private const string UNCHANGED = 'unchanged';

    /** What is done with a program the source gives none of the sessions of. */
    private const string NOT_READ = 'notRead';

    /** What is done with a program whose new description is beyond a description's rules. */
    private const string REFUSED = 'refused';

    /** The words of each outcome, in the order the counts are printed. */
    private const array WORDS = [
        self::WRITE => 'description from the source',
        self::CHANGED => 'left as it is, a person changed its description',
        self::UNCHANGED => 'unchanged, its description is the source\'s already',
        self::NOT_READ => 'left as it is, the source gave none of its events',
        self::REFUSED => 'left as it is, the source\'s description is too long or holds a character a description does not take',
    ];

    /**
     * Artisan makes every command when it starts, before a run is asked for, and the programs part's
     * services need the master key, so they are made when the script runs, as
     * {@see GrantStartingCertificationsCommand} makes its own.
     *
     * @param  Container  $container  Makes the services the run uses.
     */
    public function __construct(private readonly Container $container)
    {
        parent::__construct();
    }

    /**
     * Find the source, read what each program's newest session says now, and, when told to, write it.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $plugin = $this->sourceNamed();
        if (is_string($plugin)) {
            $this->error($plugin.' Nothing was done.');

            return self::FAILURE;
        }
        $this->line("Source: {$plugin->name()} ({$plugin->id->value})");
        $source = $this->container->make(PluginRegistry::class)->importSource($plugin);
        if ($source instanceof Refusal) {
            $this->error('The source cannot be read: '.$source->message.' Nothing was done.');

            return self::FAILURE;
        }

        $descriptions = $this->container->make(ImportedProgramDescriptions::class);
        $programs = $descriptions->of((int) $plugin->recordId);
        $wanted = [];
        foreach ($programs as $found) {
            if (! $found['changedByPerson']) {
                array_push($wanted, ...$found['sessionIds']);
            }
        }
        $records = $descriptions->read($source, array_values(array_unique($wanted)), function (int $try): void {
            $this->warn("The source is at its limit of requests; waiting a minute before reading again (try {$try} of ".ImportedProgramDescriptions::LIMIT_TRIES.').');
        });
        if ($records instanceof Refusal) {
            $this->error('The source refused a read: '.$records->message.' Nothing was done.');

            return self::FAILURE;
        }

        $counts = array_fill_keys(array_keys(self::WORDS), 0);
        $writes = [];
        foreach ($programs as $found) {
            $program = $found['program'];
            [$outcome, $description] = $this->outcome($found['changedByPerson'], $found['sessionIds'], $records, $program);
            $counts[$outcome]++;
            if ($outcome === self::WRITE) {
                $writes[] = ['program' => $program, 'description' => (string) $description];
            } else {
                $this->line("{$program->name} ({$program->public_id}): ".self::WORDS[$outcome].'.');
            }
        }

        $rows = array_map(static fn (array $write): array => [$write['program']->name, $write['program']->public_id, mb_strimwidth(str_replace("\n", ' ', $write['description']), 0, 60, '...')], $writes);
        if (! $this->confirmChanges($run, ['Program', 'Id', 'Description from the source'], $rows)) {
            $this->countLine($counts, true);

            return self::SUCCESS;
        }

        $programService = $this->container->make(Programs::class);
        $written = 0;
        foreach ($writes as $write) {
            $changed = $programService->change($write['program'], new ProgramChange(null, $write['description'], null, false, null, false, null, null));
            if ($changed instanceof Refusal) {
                $counts[self::WRITE] = $written;
                $this->error("Stopped at {$write['program']->name} ({$write['program']->public_id}): ".$changed->message);
                $this->countLine($counts, false);
                $this->error('Nothing more was written.');

                return self::FAILURE;
            }
            $written++;
        }
        $this->countLine($counts, false);

        return self::SUCCESS;
    }

    /**
     * The import source the run reads, or why there is none.
     *
     * @return InstalledPlugin|string The source; the reason, a sentence ending in a full stop.
     */
    private function sourceNamed(): InstalledPlugin|string
    {
        $sources = array_values(array_filter(
            $this->container->make(ImportRuns::class)->sources(),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && $plugin->can(ImportType::Events->ability()),
        ));
        $option = $this->option('source');
        $named = is_string($option) ? trim($option) : '';
        if ($named !== '') {
            foreach ($sources as $plugin) {
                if ($plugin->id->value === $named) {
                    return $plugin;
                }
            }

            return "--source: no import source in use that reads events has the id {$named}.".$this->listed($sources);
        }
        if ($sources === []) {
            return 'No import source in use reads events.';
        }
        if (count($sources) > 1) {
            return 'Several import sources are in use: name one with --source=<plugin id>.'.$this->listed($sources);
        }

        return $sources[0];
    }

    /**
     * The sources in use, one to a line, after a line's end; nothing where there are none.
     *
     * @param  list<InstalledPlugin>  $sources  The sources.
     */
    private function listed(array $sources): string
    {
        return implode('', array_map(static fn (InstalledPlugin $plugin): string => "\n  {$plugin->name()}: --source={$plugin->id->value}", $sources));
    }

    /**
     * What is done with one program, with the description it is given where it is written.
     *
     * @param  bool  $changedByPerson  Whether a person changed its description.
     * @param  list<string>  $sessionIds  The source's ids for its sessions.
     * @param  array<string, ImportedRecord>  $records  The sessions read, by the source's id.
     * @param  Program  $program  The program.
     * @return array{0: string, 1: ?string} The outcome, and the description where it is written.
     */
    private function outcome(bool $changedByPerson, array $sessionIds, array $records, Program $program): array
    {
        if ($changedByPerson) {
            return [self::CHANGED, null];
        }
        $newest = null;
        $newestStart = null;
        foreach ($sessionIds as $sessionId) {
            $record = $records[$sessionId] ?? null;
            if ($record === null) {
                continue;
            }
            $start = ImportFields::moment($record->fields, ImportFields::STARTS_AT);
            $start = $start instanceof \DateTimeImmutable ? $start : null;
            if ($newest === null || ($start !== null && ($newestStart === null || $start > $newestStart))) {
                $newest = $record;
                $newestStart = $start;
            }
        }
        if ($newest === null) {
            return [self::NOT_READ, null];
        }
        $given = $newest->fields[ImportFields::DESCRIPTION] ?? null;
        $description = DocumentText::body(is_string($given) ? trim($given) : '');
        if (mb_strlen($description) > ProgramFields::DESCRIPTION_MAX || ! PlainDocumentText::body()->takes($description)) {
            return [self::REFUSED, null];
        }
        if ($description === (string) $program->description) {
            return [self::UNCHANGED, null];
        }

        return [self::WRITE, $description];
    }

    /**
     * Print the counts of the run.
     *
     * @param  array<string, int>  $counts  How many programs of each outcome.
     * @param  bool  $wouldBe  Whether nothing was written, so the count of writes is of what would be written.
     */
    private function countLine(array $counts, bool $wouldBe): void
    {
        $this->info(($wouldBe ? 'To write ' : 'Written ').$counts[self::WRITE]
            .", changed by a person {$counts[self::CHANGED]}, unchanged {$counts[self::UNCHANGED]}"
            .", none of its events read {$counts[self::NOT_READ]}, refused {$counts[self::REFUSED]}.");
    }
}
