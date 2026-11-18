<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentAudience;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The plans and roles a page's audience names, read from the API (docs/design.md CNT-1, listPlans,
 * listRoles): for the form, every plan and role a page may be shown to, each list or the refusal of it;
 * for a screen that shows audiences, the name of each plan and role they name, asked only where one of
 * them names one. A page's audience names a plan or a role by its id alone, so its name comes from these
 * lists, one call for each; a name a list does not give is left out, and the screen says "a plan" or
 * "a role" in its place.
 */
final readonly class PageAudiences
{
    /** The most plans or roles one list call asks for: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A list's refusal, as the form shows it.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The plans and roles the form offers, by id with their names, or each list's refusal.
     *
     * @return array{plans: array<string, string>|ShownRefusal, roles: array<string, string>|ShownRefusal}
     */
    public function choices(): array
    {
        $plans = $this->api->listPlans(null, self::MOST);
        $roles = $this->api->listRoles(null, self::MOST);

        return [
            'plans' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans')
                : array_column(array_map(static fn (Plan $plan): array => ['id' => $plan->id, 'name' => $plan->name], $plans->items), 'name', 'id'),
            'roles' => $roles instanceof Refusal ? $this->refusals->forPerson($roles, 'listRoles')
                : array_column(array_map(static fn (Role $role): array => ['id' => $role->id, 'name' => $role->name], $roles->items), 'name', 'id'),
        ];
    }

    /**
     * The names of the plans and roles some audiences name, by id: a list is read only where an audience
     * names one of its records, and a list that is refused names none.
     *
     * @param  list<?DocumentAudience>  $audiences  The audiences shown.
     * @return array<string, string>
     */
    public function names(array $audiences): array
    {
        $sets = array_map(static fn (?DocumentAudience $audience): PeopleSetKey|string|null => $audience?->set, $audiences);
        $names = [];
        if (in_array(PeopleSetKey::OnPlan, $sets, true)) {
            $plans = $this->api->listPlans(null, self::MOST);
            foreach ($plans instanceof Refusal ? [] : $plans->items as $plan) {
                $names[$plan->id] = $plan->name;
            }
        }
        if (in_array(PeopleSetKey::RoleHolders, $sets, true)) {
            $roles = $this->api->listRoles(null, self::MOST);
            foreach ($roles instanceof Refusal ? [] : $roles->items as $role) {
                $names[$role->id] = $role->name;
            }
        }

        return $names;
    }
}
