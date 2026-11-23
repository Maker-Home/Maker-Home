<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use App\Services\Audit\WorkingStore;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The import's references to people, for a merge (docs/design.md MEM-14): the links from a source's
 * people and the runs that brought one person up to date. Both move to the person kept, so the person
 * merged in keeps coming up to date from the source as the person kept. Who started a run is named by
 * public id, as the trail names people, and stays as it was.
 *
 * Where both people were linked from one source, the person kept then has two links from it. The import
 * brings that person's details from the older link alone and counts the other record refused
 * ({@see PeopleImport}), so two runs never write the two records over each other.
 *
 * Each notice sent that asked the person merged for the agreements or their ID check moves too (MIG-24), and
 * one whose number the person kept has of the same notice already is dropped, so the kept person's
 * reminders go on from their own. Until that table is there, there is none to move.
 */
final readonly class ImportsReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ImportRuns  $runs  Moves the runs, which are working state.
     * @param  WorkingStore  $store  The notices sent to members brought by the import.
     * @param  ImportedMemberNoticesTable  $notices  Whether those notices are kept yet.
     */
    public function __construct(
        private ImportRuns $runs,
        private WorkingStore $store,
        private ImportedMemberNoticesTable $notices,
    ) {}

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (ImportLink::query()->where('person_id', $from)->orderBy('id')->get() as $link) {
            $link->person_id = $to;
            $link->save();
        }
        $this->runs->movePerson($from, $to);
        if ($this->notices->isThere()) {
            $this->store->statement(
                WorkingTable::ImportedMemberNotices,
                'DELETE FROM imported_member_notices merged WHERE merged.person_id = ? AND EXISTS (SELECT 1 FROM imported_member_notices kept WHERE kept.person_id = ? AND kept.notification_key = merged.notification_key AND kept.number = merged.number)',
                [$from, $to],
            );
            $this->store->statement(WorkingTable::ImportedMemberNotices, 'UPDATE imported_member_notices SET person_id = ? WHERE person_id = ?', [$to, $from]);
        }
    }
}
