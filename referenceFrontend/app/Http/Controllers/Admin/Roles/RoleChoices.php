<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\RoleList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The roles the list of who has which role is filtered by (docs/design.md ADM-1, listRoles): the API's,
 * asked only of a person who may list roles, up to the largest page it gives.
 */
final readonly class RoleChoices implements RecordChoices
{
    /** The most roles offered: the largest page the API gives. */
    private const int ROLES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The roles, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not list roles, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        if (! $this->access->mayCall('listRoles')) {
            return null;
        }
        $roles = $this->api->listRoles(limit: self::ROLES);
        if (! $roles instanceof RoleList) {
            return null;
        }
        $choices = [];
        foreach ($roles->items as $role) {
            $choices[$role->id] = $role->name;
        }

        return $choices;
    }
}
