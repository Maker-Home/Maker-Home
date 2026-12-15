<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\SessionRequests\SessionRequest;
use App\Services\Areas\Areas;
use App\Support\Api\Caller;

/**
 * Which session requests a caller reaches by a permission that may be limited to an area (docs/design.md EVT-17,
 * PRM-5): every one for a caller who holds it for every record, and otherwise the suggestions that name an area
 * under the areas their limited holdings name, every area inside each included. A request that names no area is
 * reached only by a holder for every record.
 */
final readonly class SessionRequestAuthorization
{
    /**
     * @param  LimitedAuthorization  $limits  Which areas a caller's limited holdings name.
     * @param  Areas  $areas  The areas inside each.
     */
    public function __construct(
        private LimitedAuthorization $limits,
        private Areas $areas,
    ) {}

    /**
     * Null where the caller holds the permission for every record; otherwise the row keys of the areas their
     * limits reach, every area inside each included, which is none where they name none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @return ?list<int>
     */
    public function areaKeys(Caller $caller, Permission $permission): ?array
    {
        $named = $this->limits->listLimitedRecordIds($caller, $permission, HoldingLimitType::Area);

        return $named === null ? null : $this->areas->keysWithin($named);
    }

    /**
     * Whether the caller reaches a request by a permission as an admin does: every request for a holder for every
     * record, and otherwise a suggestion whose area is under their limits.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  SessionRequest  $request  The request.
     */
    public function isAuthorized(Caller $caller, Permission $permission, SessionRequest $request): bool
    {
        $keys = $this->areaKeys($caller, $permission);

        return $keys === null || ($request->area_id !== null && in_array($request->area_id, $keys, true));
    }
}
