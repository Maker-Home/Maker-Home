<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\DocumentAudience;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The plans, roles and certifications a document's audience names, read from the API (docs/design.md
 * CNT-1, CNT-7, listPlans, listRoles, listCertifications): for the forms, every plan, role and
 * certification a document may be for, each list or the refusal of it, a deleted certification left out,
 * the three asked together in one round of the request's pool;
 * for a screen that shows audiences, the name of each one they name, asked only where one of them names
 * one. A document's audience names a plan, a role or a certification by its id alone, so its name comes
 * from these lists, one call for each; a name a list does not give is left out, and the screen says
 * "a plan", "a role" or "a certification" in its place.
 */
final readonly class DocumentAudiences
{
    /** The most plans, roles or certifications one list call asks for: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads, which send the three lists of the forms together.
     * @param  RefusalsForPeople  $refusals  A list's refusal, as the form shows it.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The plans, roles and certifications the forms offer, by id with their names, or each list's refusal.
     *
     * @return array{plans: array<string, string>|ShownRefusal, roles: array<string, string>|ShownRefusal, certifications: array<string, string>|ShownRefusal}
     */
    public function choices(): array
    {
        $plansAsked = $this->pool->listPlans(null, self::MOST);
        $rolesAsked = $this->pool->listRoles(null, self::MOST);
        $certificationsAsked = $this->pool->listCertifications(limit: self::MOST);
        $this->pool->send();
        $plans = $plansAsked->answer();
        $roles = $rolesAsked->answer();
        $certifications = $certificationsAsked->answer();

        return [
            'plans' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans')
                : array_column(array_map(static fn (Plan $plan): array => ['id' => $plan->id, 'name' => $plan->name], $plans->items), 'name', 'id'),
            'roles' => $roles instanceof Refusal ? $this->refusals->forPerson($roles, 'listRoles')
                : array_column(array_map(static fn (Role $role): array => ['id' => $role->id, 'name' => $role->name], $roles->items), 'name', 'id'),
            'certifications' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications')
                : array_column(array_map(static fn (Certification $certification): array => ['id' => $certification->id, 'name' => $certification->name],
                    array_values(array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null))), 'name', 'id'),
        ];
    }

    /**
     * The names of the plans, roles and certifications some audiences name, by id: a list is read only
     * where an audience names one of its records, and a list that is refused names none.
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
        if (in_array(PeopleSetKey::CertificationHolders, $sets, true)) {
            $certifications = $this->api->listCertifications(limit: self::MOST);
            foreach ($certifications instanceof Refusal ? [] : $certifications->items as $certification) {
                $names[$certification->id] = $certification->name;
            }
        }

        return $names;
    }
}
