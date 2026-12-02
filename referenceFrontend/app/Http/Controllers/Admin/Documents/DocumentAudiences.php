<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The plans, roles and certifications a document's audience names, read from the API (docs/design.md
 * CNT-1, CNT-7, listPlans, listRoles, listCertifications): for the forms, every plan, role and
 * certification a document may be for, each list or the refusal of it, a deleted certification left out,
 * the three asked together in one round of the request's pool. A screen that only shows an audience reads
 * none of them: the audience names its plan, role or certification by its id and its name.
 */
final readonly class DocumentAudiences
{
    /** The most plans, roles or certifications one list call asks for: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads, which send the three lists of the forms together.
     * @param  RefusalsForPeople  $refusals  A list's refusal, as the form shows it.
     */
    public function __construct(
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
}
