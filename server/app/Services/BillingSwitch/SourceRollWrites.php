<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\PluginState;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\PlanImport;
use App\Services\Integrations\GuardedImportSourcePlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipPlans;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\BillingSwitch\SourceRollEntry;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes the import source's roll to match what {@see SourceRoll} decides, while the roll is still read
 * (docs/design.md MIG-42, MIG-29, QUE-2): the work of the hourly job. It decides nothing of what the
 * source should show: each item of the task list Out of step with the source is asked of the roll again,
 * and what is written is what the roll says. Only a source that declares it writes the roll is written,
 * through its guard, which refuses every write outside production before the source is asked (OPS-6).
 *
 * For each such source it takes the source's run lock, as a starter of a run does, so it never writes
 * while a run of that source is at work, and stops for this hour where one is. It reads the task list's
 * items, oldest first, and asks the roll again for each, under the lock. It leaves for the membership
 * role, writing nothing: a person on a household's plan who is not its payer, whom the source keeps
 * apart and who is added by hand; a person with no email address and no link to the source; a person
 * wanted added on a plan the import's plan map gives no single level of the source for; and one wanted in
 * force with no last day paid here.
 *
 * Writing is off until an admin turns it on ({@see BillingSwitchSettings::WRITES_ENABLED}), and that setting
 * is read on a site named production alone. While it is off the work does everything but send: it keeps,
 * for the task list to show, what it would write for each person, and sends nothing. A person linked to two
 * records at the source is left too, since which is theirs is a person's to settle. What was written,
 * refused, or left, and why, is kept once for each state of a person ({@see SourceRollWriteLog}).
 *
 * Each write the source makes, or finds already made, is followed by the person's link to the record it
 * names where they had no link to the source, and by a refresh of the person from the source at once, as
 * a run worked by the holder of the run lock, which links the membership as the import links one of that
 * source; so the item leaves when the mirror agrees. A write the source refuses is the plugin's fault,
 * which the guard records, and the next item is written; a source that cannot be reached, has no key to
 * write, or is refused outside production stops the work until the next hour. Each write finds the
 * record first and writes nothing where it already shows what is asked; a record found by the email
 * address is checked for a link to another person here before anything is written to it, so the work is safe to run
 * twice, safe to stop part way, and writes a record at most once for one state.
 */
final readonly class SourceRollWrites
{
    /**
     * @param  ImportRuns  $runs  The import sources.
     * @param  PluginRegistry  $registry  Hands each source out, guarded.
     * @param  NamedLock  $locks  The source's run lock.
     * @param  SourceOutOfStepTaskList  $taskList  The items out of step.
     * @param  SourceRoll  $roll  What the source should show of each person, asked again for each item.
     * @param  ImportLinks  $links  The person's link to the source.
     * @param  ImportEngine  $engine  The refresh of a person, worked at once.
     * @param  PlanImport  $imports  The plan each of the source's plans maps to, by the plan map or by a link.
     * @param  MembershipPlans  $plans  The plan a membership is on now.
     * @param  PersonRepository  $people  A person's email address.
     * @param  ConnectionResolverInterface  $connections  The transaction a link is made in. Its default connection is asked at each call.
     * @param  LoggerInterface  $log  The log.
     * @param  RuntimeEnvironment  $environment  Whether this is production by name, the only site where the setting that turns writing on is read.
     * @param  SettingsReader  $settings  Whether writing is turned on.
     * @param  SourceRollWriteLog  $kept  What was done for each person, for the task list to show.
     */
    public function __construct(
        private ImportRuns $runs,
        private PluginRegistry $registry,
        private NamedLock $locks,
        private SourceOutOfStepTaskList $taskList,
        private SourceRoll $roll,
        private ImportLinks $links,
        private ImportEngine $engine,
        private PlanImport $imports,
        private MembershipPlans $plans,
        private PersonRepository $people,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
        private RuntimeEnvironment $environment,
        private SettingsReader $settings,
        private SourceRollWriteLog $kept,
    ) {}

    /**
     * Write every source that writes its roll, as far as this hour allows.
     *
     * @return array{written: int, unchanged: int, skipped: int, refused: int, wouldWrite: int, stopped: int} How
     *                                                                                                        many writes changed a record, found one already right, were left for a person, were refused, would have been sent while writing is off, and how many sources stopped early.
     */
    public function work(): array
    {
        $tally = ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'refused' => 0, 'wouldWrite' => 0, 'stopped' => 0];
        foreach ($this->runs->sources() as $source) {
            if ($source->recordId === null || $source->state !== PluginState::InUse || $source->unfit !== null || ! $source->can(ImportSourceAbility::WritesMemberships)) {
                continue;
            }
            $this->workSource($source, $tally);
        }

        return $tally;
    }

    /**
     * Write one source's roll under its run lock.
     *
     * @param  InstalledPlugin  $source  The source, which writes its roll.
     * @param  array{written: int, unchanged: int, skipped: int, refused: int, wouldWrite: int, stopped: int}  $tally  What was done; added to.
     */
    private function workSource(InstalledPlugin $source, array &$tally): void
    {
        $pluginId = (int) $source->recordId;
        $lock = ImportRuns::RUN_LOCK.$pluginId;
        if (! $this->locks->acquireForSession($lock, 0.0)) {
            $this->log->info('The source\'s roll was not written this hour: a run of the source is at work', ['plugin' => $source->name()]);
            $tally['stopped']++;

            return;
        }
        try {
            $writer = $this->registry->importSource($source);
            if ($writer instanceof Refusal) {
                $this->log->warning('The source\'s roll was not written this hour', ['plugin' => $source->name(), 'code' => $writer->code->value]);
                $tally['stopped']++;

                return;
            }
            // Outside production by name the setting is not read, and the guard refuses the first write. The
            // guard reads the setting again on every write, so turning it off stops this run at its next.
            $sends = ! $this->environment->namedProduction() || $this->settings->boolean(BillingSwitchSettings::WRITES_ENABLED);
            foreach (self::oldestFirst($this->taskList->list()) as $item) {
                if (! $this->writeItem($source, $writer, $item, $sends, $tally)) {
                    $tally['stopped']++;

                    return;
                }
            }
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Write one item, asked of the roll again; while writing is off, keep what would be written and send
     * nothing.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  GuardedImportSourcePlugin  $writer  The source, guarded.
     * @param  TaskDetails  $item  The item.
     * @param  bool  $sends  Whether the write is sent: false while writing is off, on a production site.
     * @param  array{written: int, unchanged: int, skipped: int, refused: int, wouldWrite: int, stopped: int}  $tally  What was done; added to.
     * @return bool Whether the work goes on: false where the source cannot be written this hour.
     */
    private function writeItem(InstalledPlugin $source, GuardedImportSourcePlugin $writer, TaskDetails $item, bool $sends, array &$tally): bool
    {
        $entry = $this->entryNow($item);
        if ($entry === null) {
            return true;
        }
        $pluginId = (int) $source->recordId;
        $references = $this->links->personReferences($pluginId, [$entry->person->id]);
        // Two links to the source are two records there for one person here: which is theirs is a person's to settle.
        $write = count($references) > 1 ? 'The person is linked to more than one record at the source, and none is chosen.' : $this->writeOf($source, $entry, $references[0] ?? null);
        if (is_string($write)) {
            $this->keep($pluginId, $entry, $entry->details->wanted, null, SourceRollWriteOutcome::Left, $write);
            $this->log->info('A write of the source\'s roll was left for a person', ['plugin' => $source->name(), 'personId' => $entry->person->public_id, 'membershipId' => $entry->membership->public_id]);
            $tally['skipped']++;

            return true;
        }
        if (! $sends) {
            $this->keep($pluginId, $entry, $write->wanted, $write->paidThrough, SourceRollWriteOutcome::WouldWrite, null);
            $tally['wouldWrite']++;

            return true;
        }
        $write = $write->byLink() ? $write : $this->foundFirst($source, $writer, $entry, $write);
        $result = $write instanceof Refusal ? $write : $writer->writeMembership($write, $entry->person->public_id);
        if ($result instanceof Refusal) {
            $stops = $result->code === RefusalCode::Unavailable || $result->code === RefusalCode::RealSystemInDevelopment;
            $this->log->warning($stops ? 'The source\'s roll was not written this hour' : 'A write of the source\'s roll was refused', ['plugin' => $source->name(), 'personId' => $entry->person->public_id, 'code' => $result->code->value]);
            if ($stops) {
                return false;
            }
            $this->keep($pluginId, $entry, $entry->details->wanted, $write instanceof RollWrite ? $write->paidThrough : null, SourceRollWriteOutcome::Refused, $result->message);
            $tally['refused']++;

            return true;
        }
        $tally[$result->changed ? 'written' : 'unchanged']++;
        $this->keep($pluginId, $entry, $write->wanted, $write->paidThrough, SourceRollWriteOutcome::Written, null);
        $this->log->info('The source\'s roll was written', ['plugin' => $source->name(), 'personId' => $entry->person->public_id, 'membershipId' => $entry->membership->public_id, 'wanted' => $write->wanted->value, 'changed' => $result->changed]);
        if ($references === []) {
            $this->linkPerson($source, $entry->person, $result);
        }
        $refreshed = $this->engine->runNow($source, false, $entry->person, null);
        if ($refreshed instanceof Refusal) {
            $this->log->warning('A person written to the source\'s roll was not refreshed', ['plugin' => $source->name(), 'personId' => $entry->person->public_id, 'code' => $refreshed->code->value]);
        }

        return true;
    }

    /**
     * A write by the email address, checked before anything is written: the source is asked which record
     * it would be made to, and where another person here is linked to that record it is refused and
     * nothing is written; where it is free, the write in force or not in force is made to it by its id, so
     * the record checked is the record written. A write that adds is left as it is: a record it finds is
     * adopted and nothing is written to it.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  GuardedImportSourcePlugin  $writer  The source, guarded.
     * @param  SourceRollEntry  $entry  Where the person stands, linked to no record of the source.
     * @param  RollWrite  $write  The write, by the email address.
     * @return RollWrite|Refusal The write to send; a refusal of the source's, or with code `invalidArgument` where
     *                           another person here is linked to the record found.
     */
    private function foundFirst(InstalledPlugin $source, GuardedImportSourcePlugin $writer, SourceRollEntry $entry, RollWrite $write): RollWrite|Refusal
    {
        $found = $writer->findMembership($write, $entry->person->public_id);
        if ($found === null || $found instanceof Refusal) {
            return $found ?? $write;
        }
        $other = $this->links->find((int) $source->recordId, ImportLinkType::Person, $found);
        if ($other !== null && $other->person_id !== $entry->person->id) {
            return new Refusal(RefusalCode::InvalidArgument, 'The record found at the source by this person\'s email address is linked to another person here, so nothing is written to it.', 'Which person the record is is settled by a person, often by merging the two.');
        }

        return match ($write->wanted) {
            SourceRollWanted::InForce => RollWrite::inForce($found, null, (string) $write->paidThrough),
            SourceRollWanted::NotInForce => RollWrite::notInForce($found, null),
            SourceRollWanted::Added => $write,
        };
    }

    /**
     * Keep what was done for an item's person, for the task list to show.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  SourceRollEntry  $entry  Where the person stands.
     * @param  SourceRollWanted  $wanted  What their record was to show.
     * @param  ?string  $paidThrough  The last day paid the write carried; null for none.
     * @param  SourceRollWriteOutcome  $outcome  What came of it.
     * @param  ?string  $detail  Why, where it was refused or left.
     */
    private function keep(int $pluginId, SourceRollEntry $entry, SourceRollWanted $wanted, ?string $paidThrough, SourceRollWriteOutcome $outcome, ?string $detail): void
    {
        $this->kept->record($pluginId, $entry->person, $entry->membership, $wanted, $paidThrough, $outcome, $detail);
    }

    /**
     * Where an item's person stands against the roll now, while still out of step; null where they no
     * longer are.
     *
     * @param  TaskDetails  $item  The item.
     */
    private function entryNow(TaskDetails $item): ?SourceRollEntry
    {
        $membershipId = $item->sourceRoll?->membershipId->value;
        $membership = $membershipId === null ? null : Membership::query()->where('public_id', $membershipId)->first();
        if ($membership === null || $item->person === null) {
            return null;
        }
        foreach ($this->roll->of([$membership]) as $entry) {
            if ($entry->person->id === $item->person->id && $entry->outOfStep) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The write that makes a person's record what the roll says, or why it is left for a person.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  SourceRollEntry  $entry  Where the person stands.
     * @param  ?string  $reference  The source's id for the person's record, from their link; null for none.
     * @return RollWrite|string The write; the reason, kept for the task list, where it is left.
     */
    private function writeOf(InstalledPlugin $source, SourceRollEntry $entry, ?string $reference): RollWrite|string
    {
        $membership = $entry->membership;
        if ($membership->household_id !== null && Household::query()->whereKey($membership->household_id)->value('payer_person_id') !== $entry->person->id) {
            return 'A person on a household\'s plan who does not pay for it is added and changed at the source by hand.';
        }
        // The address finds a record only where the person has no link at all, and only under their names.
        $email = $reference === null ? $this->people->getEmail($entry->person)?->value : null;
        if ($email === null && $reference === null) {
            return 'The person has no email address and no link to the source.';
        }
        [$firstName, $lastName] = $reference === null ? self::namesOf($entry->person) : [null, null];
        if ($reference === null && $firstName === '') {
            return 'The person has no name on record to find them by at the source.';
        }

        return match ($entry->details->wanted) {
            SourceRollWanted::NotInForce => RollWrite::notInForce($reference, $email, $firstName, $lastName),
            SourceRollWanted::InForce => $entry->details->paidThroughHere === null ? 'Nothing is paid here yet, so no last day paid is written.' : RollWrite::inForce($reference, $email, $entry->details->paidThroughHere, $firstName, $lastName),
            SourceRollWanted::Added => $this->added($source, $entry, $email),
        };
    }

    /**
     * The write that adds a person, on the source's one level for the membership's plan.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  SourceRollEntry  $entry  Where the person stands.
     * @param  ?string  $email  Their email address; null for none.
     * @return RollWrite|string The write; the reason, kept for the task list, where it is left.
     */
    private function added(InstalledPlugin $source, SourceRollEntry $entry, ?string $email): RollWrite|string
    {
        if ($email === null) {
            return 'The person has no email address and no link to the source.';
        }
        $plan = $this->plans->now($entry->membership);
        $levels = array_keys(array_filter($source->recordId === null ? [] : $this->imports->planMap($source->recordId, $source->name()), static fn (Plan $mapped): bool => $mapped->id === $plan->id));
        if (count($levels) !== 1) {
            return 'The plan map gives no single level of the source for the membership\'s plan.';
        }
        [$firstName, $lastName] = self::namesOf($entry->person);
        if ($firstName === '') {
            return 'The person has no name on record to add them by.';
        }

        return RollWrite::added($email, $firstName, $lastName, (string) $levels[0]);
    }

    /**
     * Link a person to the record the source wrote or found, as the import links one, where nobody else is
     * linked to it.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  Person  $person  The person, linked to none of its records.
     * @param  RollWritten  $written  What the source answered.
     */
    private function linkPerson(InstalledPlugin $source, Person $person, RollWritten $written): void
    {
        $pluginId = (int) $source->recordId;
        $this->connections->connection()->transaction(function () use ($pluginId, $person, $written, $source): void {
            $other = $this->links->find($pluginId, ImportLinkType::Person, $written->sourcePersonId);
            if ($other !== null && $other->person_id !== $person->id) {
                $this->log->warning('The source\'s record written for a person is linked to another person here, so it was not linked', ['plugin' => $source->name(), 'personId' => $person->public_id]);

                return;
            }
            if ($other === null) {
                $this->links->link($pluginId, ImportLinkType::Person, $written->sourcePersonId, $person->id);
            }
        });
    }

    /**
     * A person's two names for the source, from the name on record: the last word is the last name and
     * the rest the first, as the import joins the two; one word is a first name alone.
     *
     * @param  Person  $person  The person.
     * @return array{0: string, 1: string}
     */
    private static function namesOf(Person $person): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $person->legal_name));
        $space = mb_strrpos($name, ' ');

        return $space === false ? [$name, ''] : [mb_substr($name, 0, $space), mb_substr($name, $space + 1)];
    }

    /**
     * The items, the one out of step longest first.
     *
     * @param  list<TaskDetails>  $items  The items.
     * @return list<TaskDetails>
     */
    private static function oldestFirst(array $items): array
    {
        usort($items, static fn (TaskDetails $one, TaskDetails $other): int => [$one->since, $one->recordId->value] <=> [$other->since, $other->recordId->value]);

        return $items;
    }
}
