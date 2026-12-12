<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;
use App\Enums\WorkingTable;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\Tasks\SourceRollWriteDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * What the hourly write of the import source's roll did for each person (docs/design.md MIG-42, QUE-2),
 * in the working table `source_roll_writes`, for the task list Out of step with the source to show on each
 * item: written, what would have been written while writing is off, refused by the source, or left for
 * the membership role, with why. A row is written once for one state: where the person's last row of the
 * source says the same, nothing is written, so an hour that meets the same again adds nothing. It holds
 * the person's id and never an address or a name; what the source should show is never read from here
 * (P6).
 *
 * Code that ran before the table was made reads it now (codingStandards, Database changes: code survives
 * a pending migration): while the table is not there, nothing is written and every person reads as one
 * the job has done nothing for. It holds people, so a merge moves the rows to the person kept.
 */
final readonly class SourceRollWriteLog implements PersonReferenceHolder
{
    /** A column of the table, by which it is known to be there. */
    private const string THERE = 'source_roll_writes.id';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  KeyColumns  $columns  Whether the table is there yet.
     * @param  ClockInterface  $clock  When a row is written.
     */
    public function __construct(
        private WorkingStore $store,
        private KeyColumns $columns,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep what the job did for a person, unless their last row of the source says the same.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Person  $person  The person.
     * @param  Membership  $membership  The membership billed here that covers them.
     * @param  SourceRollWanted  $wanted  What their record there was to show.
     * @param  ?string  $paidThrough  The last day paid the write carried, `Y-m-d`; null for none.
     * @param  SourceRollWriteOutcome  $outcome  What came of it.
     * @param  ?string  $detail  Why, where it was refused or left; no address and no name.
     * @return bool Whether a row was written: false where it says what the last one did, or the table is not there yet.
     */
    public function record(int $pluginId, Person $person, Membership $membership, SourceRollWanted $wanted, ?string $paidThrough, SourceRollWriteOutcome $outcome, ?string $detail): bool
    {
        if (! $this->columns->isThere(self::THERE)) {
            return false;
        }
        $last = $this->store->table(WorkingTable::SourceRollWrites)->where('plugin_id', $pluginId)->where('person_id', $person->id)->orderByDesc('id')->first(['membership_id', 'wanted', 'paid_through', 'outcome', 'detail']);
        $row = ['membership_id' => $membership->id, 'wanted' => $wanted->value, 'paid_through' => $paidThrough, 'outcome' => $outcome->value, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500)];
        if ($last !== null && (array) $last == $row) {
            return false;
        }
        $at = CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);

        return $this->store->write(WorkingTable::SourceRollWrites, static fn (Builder $table): bool => $table->insert([...$row, 'plugin_id' => $pluginId, 'person_id' => $person->id, 'recorded_at' => $at]));
    }

    /**
     * What the job last did for each of some people, of any source, in one statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, SourceRollWriteDetails> By the people's row keys; a person it has done nothing for is left out.
     */
    public function lastOf(array $personKeys): array
    {
        if ($personKeys === [] || ! $this->columns->isThere(self::THERE)) {
            return [];
        }
        $last = [];
        $rows = $this->store->table(WorkingTable::SourceRollWrites)->whereIn('person_id', $personKeys)
            ->whereIn('id', fn (Builder $latest): Builder => $latest->from(WorkingTable::SourceRollWrites->value)->selectRaw('max(id)')->whereIn('person_id', $personKeys)->groupBy('person_id'))
            ->get(['person_id', 'wanted', 'paid_through', 'outcome', 'detail', 'recorded_at']);
        foreach ($rows as $row) {
            $outcome = SourceRollWriteOutcome::tryFrom((string) $row->outcome);
            $wanted = SourceRollWanted::tryFrom((string) $row->wanted);
            if ($outcome !== null && $wanted !== null) {
                $last[(int) $row->person_id] = new SourceRollWriteDetails($outcome, $wanted, $row->paid_through === null ? null : substr((string) $row->paid_through, 0, 10), $row->detail === null ? null : (string) $row->detail, CarbonImmutable::parse((string) $row->recorded_at)->toDateTimeImmutable());
            }
        }

        return $last;
    }

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's rows to the person kept, while the table is there.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if ($this->columns->isThere(self::THERE)) {
            $this->store->statement(WorkingTable::SourceRollWrites, 'UPDATE source_roll_writes SET person_id = ? WHERE person_id = ?', [$merge->to->id, $merge->from->id]);
        }
    }
}
