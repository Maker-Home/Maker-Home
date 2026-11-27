<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/memberships/{membershipId}/people/new` and `GET /admin/memberships/{membershipId}/people/new`:
 * the form that adds a person to a plan that covers more than one (docs/design.md MEM-2, D271,
 * addMembershipPerson), which Add a person in the head of the card of the plan's people opens in a modal,
 * on the member's Billing page and on the admin's membership page alike, and which is a page of its own
 * with script off. It asks a legal name, an email and an age group, from the organization's age groups,
 * which the page's frame has read already; it reads nothing more, and the API refuses a person the plan has
 * no place for, in its own words. Its press is {@see AddMembershipPerson}, which sends a refusal back here.
 */
final readonly class ShowAddMembershipPerson
{
    /** The form's title. */
    public const string TITLE = 'Add a person';

    /**
     * @param  OrganizationTime  $organization  The age groups.
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  UrlGenerator  $urls  The page it was opened from, and its press.
     * @param  PlanPeoplePages  $pages  The page it leads back to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private PlanPeoplePages $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): Response
    {
        $own = PlanPeoplePages::own($request);

        return new Response($this->views->make('portal.membership.addPerson', [
            'layout' => $own ? 'layouts.portal' : 'layouts.admin',
            'back' => $this->pages->backTo($request, $membershipId),
            'action' => $this->urls->route(($own ? 'portal.membership' : 'admin.memberships').'.people.add', ['membershipId' => $membershipId]),
            'bands' => $this->organization->organization()->ageBands ?? [],
            'key' => $this->keys->forForm($request, PlanPeoplePages::FORM),
            'faults' => FormFaults::fromSession($request->session()),
        ])->render());
    }
}
