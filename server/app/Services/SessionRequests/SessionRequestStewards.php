<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\SessionRequests\SessionRequest;
use App\Services\Permissions\RoleGrantReader;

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
     * The stewards of a request's area, in the order the people were first recorded; a request that names no
     * area has none.
     *
     * @param  SessionRequest  $request  The request.
     * @return list<Person>
     */
    public function of(SessionRequest $request): array
    {
        if ($request->area_id === null) {
            return [];
        }
        $stewards = [];
        foreach ($this->grants->listHolders(Permission::EventsSessionRequestView) as $holderGrants) {
            if ($holderGrants->limitedTo !== [] && $request->isUnderLimits($holderGrants->limitedTo)) {
                $stewards[] = $holderGrants->person;
            }
        }

        return $stewards;
    }
}
