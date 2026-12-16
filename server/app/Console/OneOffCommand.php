<?php

declare(strict_types=1);

namespace App\Console;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Services\Audit\CommandLineActors;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;

/**
 * The base of every one-off script: `mh oneoff <name>`, the artisan command `mh:oneoff:<name>`, a class
 * in `app/Console/Commands/` (docs/design.md OPS-15, OPS-31).
 *
 * A script declares its own arguments and options in its signature and takes its collaborators by
 * constructor. The base adds the two every script has and keeps the rules:
 *
 * - A required argument that was not given is asked for on a terminal, and refused off one.
 * - `--dry-run` is on unless it is turned off in so many words (`--dry-run=no`, or 0, false, off, n),
 *   so a script that is merely given its parameters still writes nothing. Any other value is refused,
 *   never guessed.
 * - A write names the person it is made for: `--for=<person id>`. Without it a write is asked for on a
 *   terminal and refused off one, and an empty answer is refused too: no path reaches a write run with
 *   nobody named. A write run is made as the command line acting for that person, on the host and as the
 *   account it was run from ({@see CommandLineActors}), so the audit trail records each entry as the
 *   command line's, for that person. A dry run acts as nobody, so it cannot write a record at all.
 * - The person named is found through the people part before the run, dry or not: an id that names
 *   nobody, or a record merged into another, is refused, and so is a person the script itself refuses
 *   ({@see refuseFor()}), so no entry names a person who is not on file.
 * - A script that writes no record through the audit path, but runs as a migration's work, acts for
 *   nobody ({@see actsForNobody()}): it takes no `--for`, and its write run needs no person.
 *
 * The script's work is {@see perform()}. Before it writes, it shows what would change with
 * {@see confirmChanges()}, which in a dry run stops there.
 */
abstract class OneOffCommand extends Command implements PromptsForMissingInput
{
    /** The prefix of every one-off script's artisan name. */
    public const string PREFIX = 'mh:oneoff:';

    /** The `--dry-run` values that turn it off. */
    private const array OFF = ['0', 'false', 'no', 'off', 'n'];

    /** The `--dry-run` values that keep it on. */
    private const array ON = ['1', 'true', 'yes', 'on', 'y'];

    /**
     * Read the script's `#[Signature]`, then add the two options every script has to it. Laravel's
     * constructor calls this before it builds the command's definition from the signature.
     *
     * @throws \LogicException When the script's name is not under `mh:oneoff:`.
     */
    #[\Override]
    protected function configureFromAttributes(): void
    {
        parent::configureFromAttributes();
        if (! str_starts_with((string) $this->signature, self::PREFIX)) {
            throw new \LogicException(static::class.' is a one-off script, so its name begins '.self::PREFIX);
        }
        $this->signature .= ' {--dry-run=yes : Say what would change and write nothing; --dry-run=no to write}';
        if (! $this->actsForNobody()) {
            $this->signature .= ' {--for= : The id of the person the change is made for, needed to write}';
        }
    }

    /**
     * Read the run's dry-run and person, then do the script's work: a write run as the command line
     * acting for that person.
     *
     * @param  ActorContext  $actors  Who is acting, set for a write run.
     * @param  CommandLineActors  $commandLine  Makes the command line's actor.
     * @param  PersonRepository  $people  Finds the person a run is made for.
     */
    final public function handle(ActorContext $actors, CommandLineActors $commandLine, PersonRepository $people): int
    {
        $dryRunOption = $this->option('dry-run');
        $dryRunText = strtolower(trim(is_string($dryRunOption) ? $dryRunOption : 'yes'));
        if (! in_array($dryRunText, [...self::ON, ...self::OFF], true)) {
            $this->error("--dry-run is yes or no; '{$dryRunText}' is neither, so nothing was done.");

            return self::FAILURE;
        }
        $dryRun = ! in_array($dryRunText, self::OFF, true);
        if ($this->actsForNobody()) {
            return $this->perform(new OneOffRun($dryRun, null, forNobody: true));
        }

        $forPerson = null;
        $forOption = $this->input->getOption('for');
        $forText = is_string($forOption) ? $forOption : null;
        if (! $dryRun && ($forText === null || $forText === '')) {
            if (! $this->input->isInteractive()) {
                $this->error('A write names the person it is made for: give --for=<person id>. Nothing was done.');

                return self::FAILURE;
            }
            $answer = $this->ask('Who is this change made for? Their person id');
            $forText = is_string($answer) ? $answer : null;
        }
        if ($forText !== null && $forText !== '') {
            $read = PublicId::fromText($forText);
            if ($read instanceof Refusal) {
                $this->error('--for: '.$read->message.' Nothing was done.');

                return self::FAILURE;
            }
            $person = $people->find($read->value);
            if ($person === null) {
                $this->error("--for: no person on file has the id {$read->value}, or that record was merged into another. Nothing was done.");

                return self::FAILURE;
            }
            $refused = $this->refuseFor($person);
            if ($refused !== null) {
                $this->error("--for: {$refused} Nothing was done.");

                return self::FAILURE;
            }
            $forPerson = $read;
        }

        if (! $dryRun && $forPerson === null) {
            $this->error('A write names the person it is made for: give --for=<person id>. Nothing was done.');

            return self::FAILURE;
        }
        $run = new OneOffRun($dryRun, $forPerson);
        if ($forPerson === null || $dryRun) {
            return $this->perform($run);
        }

        return $actors->actingAs($commandLine->forPerson($forPerson), fn (): int => $this->perform($run));
    }

    /**
     * Whether the script acts for nobody: it writes no record through the audit path, as a migration's work
     * does, so it takes no `--for`. Every script acts for a person unless it says otherwise.
     */
    protected function actsForNobody(): bool
    {
        return false;
    }

    /**
     * Why the script refuses to run for a person who is on file, or null when it does not: a script whose
     * changes are for one type of person only says so here. Every script runs for anyone on file unless it
     * says otherwise.
     *
     * @param  Person  $person  The person named with `--for`, who stands.
     * @return ?string The reason, a sentence ending in a full stop; null to run.
     */
    protected function refuseFor(Person $person): ?string
    {
        return null;
    }

    /**
     * The script's work.
     *
     * @param  OneOffRun  $run  Whether this is a dry run, and the person a write is for.
     * @return int The exit code: `self::SUCCESS` or `self::FAILURE`.
     */
    abstract protected function perform(OneOffRun $run): int;

    /**
     * Show the changes the script would make, and say whether to make them.
     *
     * In a dry run it says nothing was written and answers no. Otherwise a person at a terminal is asked
     * to confirm what is shown; off a terminal the parameters given are the confirmation.
     *
     * @param  OneOffRun  $run  The run.
     * @param  list<string>  $headers  The table's column names.
     * @param  list<list<string>>  $rows  One row a change.
     * @return bool Whether to write.
     */
    protected function confirmChanges(OneOffRun $run, array $headers, array $rows): bool
    {
        $this->table($headers, $rows);
        if ($rows === []) {
            $this->line('Nothing to change.');

            return false;
        }
        if ($run->dryRun) {
            $this->line('Dry run: nothing was written. Run again with --dry-run=no'.($this->actsForNobody() ? '' : ' --for=<person id>').' to write.');

            return false;
        }

        return ! $this->input->isInteractive() || $this->confirm('Write these '.count($rows).' changes?', false);
    }
}
