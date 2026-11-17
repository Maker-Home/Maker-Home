<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Recovery\MethodRequest;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The recovery part's references to people, for a merge (docs/design.md MEM-14): who pays for a case, the
 * admins who held, released and closed one, who was asked to save a method and who asked. Each is moved
 * to the person kept through the row's audit path; a row kept as it was written is moved by the merge's
 * own move. Nothing here stops a merge.
 */
final readonly class RecoveryReferenceHolder implements PersonReferenceHolder
{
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
        $from = $merge->from->id;
        foreach (RecoveryCase::query()->where('payer_person_id', $from)->orderBy('id')->get() as $case) {
            $case->movePersonReference('payer_person_id', $merge);
        }
        foreach (RecoveryClosure::query()->where('closed_by_person_id', $from)->orderBy('id')->get() as $closure) {
            $closure->movePersonReference('closed_by_person_id', $merge);
        }
        foreach (RecoveryCaseNote::query()->where('written_by_person_id', $from)->orderBy('id')->get() as $note) {
            $note->movePersonReference('written_by_person_id', $merge);
        }
        foreach (MethodRequest::query()->where('person_id', $from)->orWhere('requested_by_person_id', $from)->orderBy('id')->get() as $request) {
            foreach (['person_id', 'requested_by_person_id'] as $column) {
                if ($request->getAttribute($column) === $from) {
                    $request->movePersonReference($column, $merge);
                }
            }
        }
        foreach (RecoveryHold::query()->where('held_by_person_id', $from)->orWhere('released_by_person_id', $from)->orderBy('id')->get() as $hold) {
            if ($hold->held_by_person_id === $from) {
                $hold->held_by_person_id = $merge->to->id;
            }
            if ($hold->released_by_person_id === $from) {
                $hold->released_by_person_id = $merge->to->id;
            }
            $hold->save();
        }
    }
}
