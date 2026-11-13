<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Permissions\RoleGrant;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The permissions part's references to people, for a merge (docs/design.md MEM-14): who holds a role
 * and who gave it. Each holding moves to the person kept through its own audit path. A holding that
 * counts now of a role the kept person already holds now would say twice what the other says, so it is
 * removed. Roles belong to the person and not to a sign-in, so whose sign-in is kept changes nothing
 * here, and the part never refuses a merge.
 */
final readonly class RolesReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  RoleHoldings  $holdings  Which holdings count now.
     * @param  HoldingsMemo  $memo  Forgets what callers' roles gave, after the move.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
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
     * Move every holding and every mark of who gave one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from, $merge->to];
        $keptRoles = $this->holdings->current()->where('person_id', $to->id)->pluck('role_id')->all();
        $current = $this->holdings->current()->where('person_id', $from->id)->pluck('id')->all();
        foreach (RoleGrant::query()->where('person_id', $from->id)->orderBy('id')->get() as $grant) {
            if (in_array($grant->id, $current, true) && in_array($grant->role_id, $keptRoles, true)) {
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
