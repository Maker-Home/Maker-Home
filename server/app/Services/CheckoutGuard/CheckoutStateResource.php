<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\CheckoutGuard\ReadCheckoutState;
use App\Http\Resources\CheckoutGuard\CheckoutState;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * How public checkout stands, as its read gives it to a caller who is asked no challenge, built again under
 * the lock an admin's pause and resume take ({@see CheckoutPauses::holdingLocked()}), for the check of a
 * write's `If-Match` (docs/design.md API-26, SEC-12, SEC-29): the record is named by nothing of its own, so
 * it is answered under its type, `checkoutState`. The challenge a read may issue is worked out at each read
 * and left out of the tag, and the check issues none. Nothing to a caller without the permission the read
 * declares ({@see ReadPermission}).
 */
final readonly class CheckoutStateResource implements PathRecordResource
{
    /** The name the record is answered under. */
    public const string NAME = 'checkoutState';

    /**
     * @param  CheckoutPauses  $pauses  The pause that holds, under its lock.
     * @param  CheckoutConditions  $conditions  How checkout stands.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private CheckoutPauses $pauses,
        private CheckoutConditions $conditions,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the pause that holds, where one does, and answer how checkout stands as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, of which the state is none.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?CheckoutState
    {
        if (! $this->reads->isGranted($caller, ReadCheckoutState::class)) {
            return null;
        }
        $this->pauses->holdingLocked();

        return CheckoutState::asSomebodyReads($this->conditions->now());
    }
}
