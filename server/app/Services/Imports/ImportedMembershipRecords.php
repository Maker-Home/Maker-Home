<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\Imports\ImportedMembershipRecord;
use App\Support\Imports\ImportedMembership;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The one writer and reader of what an import source says of each record of a membership it gives
 * (docs/design.md MIG-2, MIG-23, MIG-13, MIG-27): kept for each record, placed here or not, and brought up
 * to date by each run that reads it. It is the source's word: the first day the person ever became a
 * member and whether the membership renews automatically are kept here and nowhere else, and nothing
 * acts on them, so no biller, charge, span or standing follows from them.
 *
 * While the migration that makes its table is pending, nothing is kept and the run goes on (code survives
 * a pending migration). The table once seen is remembered for as long as this object lives; one not seen
 * is asked about again.
 */
final class ImportedMembershipRecords
{
    /** Whether the table has been seen. */
    private bool $present = false;

    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction, and the catalogue asked whether the table is there. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * What the source said of a record when it last gave it; null for one it never gave, or while the
     * table is not there.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $externalId  The source's id for the record.
     */
    public function of(int $pluginId, string $externalId): ?ImportedMembershipRecord
    {
        if (! $this->isThere()) {
            return null;
        }

        return ImportedMembershipRecord::query()->where('plugin_id', $pluginId)->where('source_reference', $externalId)->first();
    }

    /**
     * What the source said of some of its records when it last gave each, by the source's id for each, in
     * one statement; a record it never gave is left out, and every one while the table is not there.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $externalIds  The source's ids for the records.
     * @return array<string, ImportedMembershipRecord>
     */
    public function ofEach(int $pluginId, array $externalIds): array
    {
        if ($externalIds === [] || ! $this->isThere()) {
            return [];
        }
        $records = [];
        foreach (ImportedMembershipRecord::query()->where('plugin_id', $pluginId)->whereIn('source_reference', $externalIds)->get() as $record) {
            $records[$record->source_reference] = $record;
        }

        return $records;
    }

    /**
     * Keep what the source says of a record now, in a transaction of its own or the caller's, and say
     * whether anything was written: a record seen for the first time is added, one that differs from what
     * was kept is brought up to date, and one that is the same is left.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedMembership  $imported  The record as the source gives it.
     */
    public function keep(int $pluginId, ImportedMembership $imported): bool
    {
        if (! $this->isThere()) {
            return false;
        }

        return $this->connections->connection()->transaction(function () use ($pluginId, $imported): bool {
            $row = ImportedMembershipRecord::query()->where('plugin_id', $pluginId)->where('source_reference', $imported->externalId)->lockForUpdate()->first()
                ?? new ImportedMembershipRecord(['plugin_id' => $pluginId, 'source_reference' => $imported->externalId]);
            $row->fill([
                'person_reference' => $imported->personReference,
                'plan_reference' => $imported->planReference,
                'paid_through' => $imported->paidThrough,
                'in_force' => $imported->inForce,
                'member_since' => $imported->memberSince,
                'renews_automatically' => $imported->renewsAutomatically,
            ]);
            if ($row->exists && ! $row->isDirty()) {
                return false;
            }
            $row->save();

            return true;
        });
    }

    /**
     * Whether the table is there, remembered once seen.
     */
    private function isThere(): bool
    {
        if ($this->present) {
            return true;
        }
        $row = $this->connections->connection()->selectOne("select exists (select 1 from information_schema.tables where table_schema = current_schema() and table_name = 'imported_membership_records') as present");
        $this->present = is_object($row) && ($row->present ?? false) === true;

        return $this->present;
    }
}
