<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipPlanChange;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The memberships part's references to people, for a merge (docs/design.md MEM-14): who holds a
 * membership, who pays for it, who assigned it and who canceled it, who asked for a change of its plan, who invited a person to its plan and who took that place, the admin who extended or cleared its grace, and who gave and took back its free months. Each row moves to the
 * person kept through its own audit path, every column of a row in one write; an extension, kept as it
 * was written, is moved by the merge's own move, and only once its table is there. Both people's memberships
 * are kept, so both histories stay, and standing is derived afresh from them. A merge changes no date
 * of a membership, so a membership the import source is in charge of is moved like any other.
 */
final readonly class MembershipReferenceHolder implements PersonReferenceHolder
{
    /** The columns of a membership that name a person. */
    private const array MEMBERSHIP_COLUMNS = ['person_id', 'payer_person_id', 'assigned_by_person_id', 'canceled_by_person_id'];

    /**
     * @param  GraceExtensionsTable  $extensionsTable  Whether the extensions' table is there yet.
     */
    public function __construct(private GraceExtensionsTable $extensionsTable) {}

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
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        $memberships = Membership::query()->where(static function (Builder $query) use ($from): void {
            foreach (self::MEMBERSHIP_COLUMNS as $column) {
                $query->orWhere($column, $from);
            }
        })->orderBy('id')->get();
        foreach ($memberships as $membership) {
            foreach (self::MEMBERSHIP_COLUMNS as $column) {
                if ($membership->getAttribute($column) === $from) {
                    $membership->setAttribute($column, $to);
                }
            }
            $membership->save();
        }
        foreach (MembershipPlanChange::query()->where('requested_by_person_id', $from)->orderBy('id')->get() as $change) {
            $change->requested_by_person_id = $to;
            $change->save();
        }
        foreach (MembershipInvitation::query()->where('invited_by_person_id', $from)->orWhere('person_id', $from)->orderBy('id')->get() as $invitation) {
            foreach (['invited_by_person_id', 'person_id'] as $column) {
                if ($invitation->getAttribute($column) === $from) {
                    $invitation->setAttribute($column, $to);
                }
            }
            $invitation->save();
        }
        foreach (FreeMonthGrant::query()->where('granted_by_person_id', $from)->orWhere('taken_back_by_person_id', $from)->orderBy('id')->get() as $grant) {
            foreach (['granted_by_person_id', 'taken_back_by_person_id'] as $column) {
                if ($grant->getAttribute($column) === $from) {
                    $grant->setAttribute($column, $to);
                }
            }
            $grant->save();
        }
        if ($this->extensionsTable->isThere()) {
            foreach (GraceExtension::query()->where('extended_by_person_id', $from)->orderBy('id')->get() as $extension) {
                $extension->movePersonReference('extended_by_person_id', $merge);
            }
        }
    }
}
