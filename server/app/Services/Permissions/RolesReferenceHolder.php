<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Permissions\RoleGrant;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The permissions part's references to people, for a merge (docs/design.md MEM-14, PRM-7): who holds a
 * role and who gave it. Each holding moves to the person kept through its own audit path, under the
 * roles' lock that every change of a holding takes.
 *
 * Where both people hold one role now, the two are folded into the kept person's holding: it keeps the
 * later of the two ends (no end being the latest), and takes the later stamp of use, and the merged
 * person's is removed. So a merge never shortens what either person held, and never leaves fewer people
 * holding the global admin permission with no end than the two were. Roles belong to the person and not
 * to a sign-in, so whose sign-in is kept changes nothing here, and the part never refuses a merge.
 */
final readonly class RolesReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  RoleService  $roles  The roles' lock.
     * @param  RoleHoldings  $holdings  Which holdings count now.
     * @param  HoldingsMemo  $memo  Forgets what callers' roles gave, after the move.
     * @param  RoleUses  $uses  Carries a folded holding's stamp of use.
     */
    public function __construct(
        private RoleService $roles,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private RoleUses $uses,
    ) {}

    /**
     * Never refused.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every holding and every mark of who gave one, inside the merge's transaction.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from, $merge->to];
        $this->roles->lock();
        $kept = [];
        foreach ($this->holdings->current()->where('person_id', $to->id)->orderBy('id')->get() as $holding) {
            $kept[$holding->role_id] ??= $holding;
        }
        $current = $this->holdings->current()->where('person_id', $from->id)->pluck('id')->all();
        foreach (RoleGrant::query()->where('person_id', $from->id)->orderBy('id')->get() as $grant) {
            $keptHolding = in_array($grant->id, $current, true) ? ($kept[$grant->role_id] ?? null) : null;
            if ($keptHolding !== null) {
                if ($keptHolding->ends_at !== null && ($grant->ends_at === null || $grant->ends_at->greaterThan($keptHolding->ends_at))) {
                    $keptHolding->ends_at = $grant->ends_at;
                    $keptHolding->save();
                }
                $this->uses->carry($grant->id, $keptHolding->id);
                $grant->delete();

                continue;
            }
            $grant->person_id = $to->id;
            $grant->save();
        }
        foreach (RoleGrant::query()->where('given_by_person_id', $from->id)->orderBy('id')->get() as $grant) {
            $grant->given_by_person_id = $to->id;
            $grant->save();
        }
        $this->memo->forget();
    }
}
