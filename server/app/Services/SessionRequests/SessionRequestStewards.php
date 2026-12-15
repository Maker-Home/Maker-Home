<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\SessionRequests\SessionRequest;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Permissions\PermissionHolderGrants;

/**
 * The stewards of a class suggestion's area (docs/design.md EVT-17, PRM-5): whoever holds the permission to view
 * session requests limited to that area, or to an area above it, now, through a role or a certification. A holder
 * for every record is an admin who manages sessions, told as the events role is, and is no steward. A request that
 * names no area has none. Worked out when asked, never stored (P6).
 */
final readonly class SessionRequestStewards
{
    /**
     * @param  RoleGrantReader  $grants  Who holds the permission, and under which limits.
     */
    public function __construct(private RoleGrantReader $grants) {}

    /**
     * The stewards of a request's area, in the order the people were first recorded.
     *
     * @param  SessionRequest  $request  The request.
     * @return list<Person>
     */
    public function of(SessionRequest $request): array
    {
        return $this->ofEach([$request])[$request->id] ?? [];
    }

    /**
     * The stewards of each of some requests' areas, the holders read once for them all; a request that names no
     * area has none.
     *
     * @param  list<SessionRequest>  $requests  The requests.
     * @return array<int, list<Person>> By the request's row key.
     */
    public function ofEach(array $requests): array
    {
        $named = array_values(array_filter($requests, static fn (SessionRequest $request): bool => $request->area_id !== null));
        $stewards = [];
        $limited = $named === [] ? [] : array_values(array_filter($this->grants->listHolders(Permission::EventsSessionRequestView), static fn (PermissionHolderGrants $holderGrants): bool => $holderGrants->limitedTo !== []));
        foreach ($named as $request) {
            $stewards[$request->id] = [];
            foreach ($limited as $holderGrants) {
                if ($request->isUnderLimits($holderGrants->limitedTo)) {
                    $stewards[$request->id][] = $holderGrants->person;
                }
            }
        }

        return $stewards;
    }
}
