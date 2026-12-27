<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Permissions\RoleGrant;
use App\Support\Contract\AtMost;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The permissions part's references to people, for a merge (MEM-14, PRM-7): who holds a
 * role and who gave it. Each holding moves to the person kept through its own audit path, under the
 * roles' lock that every change of a holding takes.
 *
 * Where both people hold one role now under the same limit, or both with none, the two are folded into the kept person's holding: it keeps the
 * later of the two ends (no end being the latest), and takes the later stamp of use, and the merged
 * person's is removed. So a merge never shortens what either person held, and never leaves fewer people
 * holding the global admin permission with no end than the two were. Roles belong to the person and not
 * to a sign-in, so whose sign-in is kept changes nothing here. Moving a holding is giving a role: each
 * holding that counts now and moves to the person kept is announced as `role.granted`, in the merge's
 * transaction, so the person, and the board where it makes a system admin, is told (PRM-7); a holding
 * folded into one the kept person has already gives them nothing new and announces nothing. For the
 * same reason a merge where either person holds a role that has not ended, or any admin permission through
 * a certification (MEM-14), is refused with `roleHolder` to a caller who does not hold the global admin
 * permission (PRM-7); a merge nobody calls for is not refused.
 */
final readonly class RolesReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  RoleService  $roles  The roles' lock.
     * @param  RoleGrantReader  $grants  Which holdings count now.
     * @param  GrantsMemo  $memo  Forgets what callers' roles gave, after the move.
     * @param  GrantUses  $uses  Carries a folded holding's stamp of use.
     * @param  Authorizer  $permissions  Whether the caller holds the global admin permission.
     * @param  RoleAnnouncements  $announcements  Announces each holding the kept person is given.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantReader $grants,
        private GrantsMemo $memo,
        private GrantUses $uses,
        private Authorizer $permissions,
        private RoleAnnouncements $announcements,
    ) {}

    /**
     * Refused with `roleHolder` when either person holds a role now, or any admin permission through a
     * certification, and the caller does not hold the global admin permission (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        // A role held by both under one limit folds into one holding, so the kept person's count is of the distinct ones.
        $held = array_unique(array_map(self::foldKey(...), $this->grants->inDate()->whereIn('person_id', [$merge->from->id, $merge->to->id])->get()->all()));
        if (count($held) > AtMost::MOST_IN_RECORD) {
            return new Refusal(RefusalCode::InvalidArgument, 'The two records hold more than '.AtMost::MOST_IN_RECORD.' roles between them. End some on one of them, then merge.', 'The person kept would hold more than '.AtMost::MOST_IN_RECORD.' roles, the most a person holds.');
        }
        if ($merge->by === null) {
            return null;
        }
        $holds = $this->grants->inDate()->whereIn('person_id', [$merge->from->id, $merge->to->id])->exists()
            || $this->grants->of($merge->from->id)->hasAnySource()
            || $this->grants->of($merge->to->id)->hasAnySource();
        if (! $holds || $this->permissions->checkAllRecords($merge->by, Permission::SystemGlobalAdmin) === true) {
            return null;
        }

        return new Refusal(RefusalCode::RoleHolder, 'One of the two records has admin permissions, so a system admin merges them.', 'A merge where either person holds a role or a permission through a certification needs system.globalAdmin (PRM-7, MEM-14).');
    }

    /**
     * Move every holding and every mark of who gave one, inside the merge's transaction, announcing each
     * holding that counts now and is given to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from, $merge->to];
        $this->roles->lock();
        $kept = [];
        foreach ($this->grants->inDate()->where('person_id', $to->id)->orderBy('id')->get() as $holding) {
            $kept[self::foldKey($holding)] ??= $holding;
        }
        $current = $this->grants->inDate()->where('person_id', $from->id)->pluck('id')->all();
        foreach (RoleGrant::query()->where('person_id', $from->id)->orderBy('id')->get() as $grant) {
            $keptHolding = in_array($grant->id, $current, true) ? ($kept[self::foldKey($grant)] ?? null) : null;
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
            if (in_array($grant->id, $current, true)) {
                $this->announcements->granted($grant);
            }
        }
        foreach (RoleGrant::query()->where('granted_by_person_id', $from->id)->orderBy('id')->get() as $grant) {
            $grant->granted_by_person_id = $to->id;
            $grant->save();
        }
        $this->memo->forget();
    }

    /**
     * What two holdings must share to be folded into one: the role and the limit, so a holding under one
     * limit is never folded into one under another or into one with none (PRM-5).
     *
     * @param  RoleGrant  $grant  A holding.
     */
    private static function foldKey(RoleGrant $grant): string
    {
        return $grant->role_id.' '.($grant->limit_type ?? '').' '.($grant->limit_record ?? '');
    }
}
