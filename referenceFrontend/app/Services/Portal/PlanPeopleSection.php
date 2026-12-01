<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\Membership;
use App\ApiClient\PendingCall;
use App\ApiClient\Plan;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Http\Request;

/**
 * What the section of a plan's other people draws (docs/design.md MEM-2, D271), on the member's Billing page
 * and the admin's membership page: drawn only where the API gave the membership's people, which it gives to the
 * payer and to an admin who may add people, and then with how many people the plan covers (`readPlan`), the
 * organization's age groups (`readOrganization`, read once a request), and the key each of its forms sends, each
 * form's its own, so a key kept after an unsure refusal comes back to that form alone.
 */
final readonly class PlanPeopleSection
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The age groups.
     * @param  IdempotencyKeys  $keys  The key of each form.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The membership's plan, added to the request's pool, as {@see values()} reads it; null where the
     * section is not drawn.
     *
     * @param  ?Membership  $membership  The membership, as read.
     * @return ?PendingCall<Plan>
     */
    public function ask(?Membership $membership): ?PendingCall
    {
        return $membership === null || $membership->people === null ? null : $this->pool->readPlan($membership->plan->id);
    }

    /**
     * The section's values, or null where it is not drawn.
     *
     * @param  Request  $request  The page's request, for the keys of a form refused.
     * @param  ?Membership  $membership  The membership as read.
     * @param  bool  $own  Whether the payer reads it, or an admin.
     * @param  ?PendingCall<Plan>  $asked  The membership's plan, asked ({@see ask()}); null to read it here.
     * @return ?array{own: bool, routes: string, covers: int, bands: list<int>, keys: array<string, string>}
     */
    public function values(Request $request, ?Membership $membership, bool $own, ?PendingCall $asked = null): ?array
    {
        if ($membership === null || $membership->people === null) {
            return null;
        }
        $plan = ($asked ?? $this->pool->readPlan($membership->plan->id))->answer();
        $keys = ['add' => $this->keys->forForm($request, PlanPeoplePages::FORM)];
        foreach ($membership->people as $person) {
            $keys['person.'.$person->person->id] = $this->keys->forForm($request, PlanPeoplePages::personForm($person->person->id));
        }
        foreach ($membership->invitations ?? [] as $invitation) {
            $keys['invitation.'.$invitation->id] = $this->keys->forForm($request, PlanPeoplePages::invitationForm($invitation->id));
        }

        return [
            'own' => $own,
            'routes' => $own ? 'portal.membership' : 'admin.memberships',
            // Where the plan cannot be read just now, the count is of the places taken.
            'covers' => $plan instanceof Plan ? $plan->peopleCovered : 1 + count($membership->people) + count($membership->invitations ?? []),
            'bands' => $this->organization->organization()->ageBands ?? [],
            'keys' => $keys,
        ];
    }
}
