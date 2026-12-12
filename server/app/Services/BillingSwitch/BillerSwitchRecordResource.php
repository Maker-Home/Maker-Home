<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\BillingSwitch\ListBillerSwitches;
use App\Http\Resources\BillingSwitch\BillerSwitch;
use App\Models\Memberships\Membership;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Audit\RecordGone;

/**
 * A membership's row of the list of the move off the import source, as {@see ListBillerSwitches} gives it to the
 * caller, built again under the switch's locks, for the check of the switch's `If-Match` (docs/design.md API-26,
 * MIG-14, MIG-16): the record the Billing switch page shows and a switch is made from. It has no read of one, so
 * its tag is its row's, and it is named by its type, since the membership's own name stands for the membership as
 * its read gives it. Its locks are the switch's, in the switch's order ({@see BillerSwitches::holdToSwitch()}). A
 * caller without the list's permission, or not given the row because they may not see its payer or holder, and
 * any caller for a membership the list has no row of, drew no version, and is asked no tag.
 */
final readonly class BillerSwitchRecordResource implements PathRecordResource
{
    /** The name a switch's `If-Match` is of. */
    public const string NAME = 'billerSwitch';

    /** The path parameter that names the membership switched. */
    private const string MEMBERSHIP = 'membershipId';

    /**
     * @param  BillerSwitches  $switches  The switch's locks.
     * @param  BillerSwitchList  $list  The list's rows.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares.
     */
    public function __construct(
        private BillerSwitches $switches,
        private BillerSwitchList $list,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the switch's locks, and answer the membership's row as the list would; nothing where the list gives
     * the caller none.
     *
     * @param  ResolvedPath  $path  The path's records, the membership among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws RecordGone When the payer was merged meanwhile.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?BillerSwitch
    {
        $named = $path->records[self::MEMBERSHIP] ?? null;
        if (! $named instanceof Membership || ! $this->reads->isGranted($caller, ListBillerSwitches::class)) {
            return null;
        }
        $locked = $this->switches->holdToSwitch($named);

        return $locked === null ? null : $this->list->row($locked, $caller);
    }
}
