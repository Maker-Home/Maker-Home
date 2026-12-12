<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Memberships\ListFreeMonthGrants;
use App\Http\Resources\Memberships\FreeMonthGrant as FreeMonthGrantResource;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A grant of free months as a row of its membership's list gives it to the caller, built again under the
 * locks a taking back takes, for the check of its `If-Match` (docs/design.md API-26, PAY-73): the billing
 * schedule's lock of the payer and then the grant's row `FOR UPDATE` ({@see FreeMonthService::holdToTakeBack()}),
 * and the row {@see ListFreeMonthGrants} gives, since a grant has no read of one. A caller the list would refuse
 * for the grant's membership drew no version, and is asked no tag.
 */
final readonly class FreeMonthGrantRecordResource implements PathRecordResource
{
    /** The path parameter that names a grant. */
    public const string PARAMETER = 'freeMonthGrantId';

    /**
     * @param  FreeMonthService  $grants  Takes the locks.
     * @param  FreeMonthGrantResources  $resources  The list's row.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the membership.
     */
    public function __construct(
        private FreeMonthService $grants,
        private FreeMonthGrantResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the grant the path names, after the payer's billing, and answer it as a row of the list; nothing
     * where the list would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the grant among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?FreeMonthGrantResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        $membership = $named instanceof FreeMonthGrant ? Membership::query()->whereKey($named->membership_id)->first() : null;
        if (! $named instanceof FreeMonthGrant || $membership === null || ! $this->reads->isGrantedFor($caller, ListFreeMonthGrants::class, $membership)) {
            return null;
        }
        $locked = $this->grants->holdToTakeBack($named);

        // Where a run held the lock past the wait, the taking back itself is refused as unavailable.
        return $this->resources->one($locked instanceof FreeMonthGrant ? $locked : $named);
    }
}
