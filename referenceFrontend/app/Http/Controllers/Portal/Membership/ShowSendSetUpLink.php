<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/memberships/{membershipId}/people/{personId}/set-up-link` and
 * `GET /admin/memberships/{membershipId}/people/{personId}/set-up-link`: the form that sends a child added to a
 * plan with no email the link to set up their own sign-in (docs/design.md MEM-2, sendMembershipPersonSetUpLink),
 * which Send again on the child's row of the card of the plan's people opens in a modal, on the member's
 * Billing page and on the admin's membership page alike, and which is a page of its own with script off.
 * It asks the child's email, which is given once. It reads nothing; the API refuses a person not on the
 * plan in its own words. Its press is {@see SendMembershipPersonSetUpLink}, which sends a refusal back here.
 */
final readonly class ShowSendSetUpLink
{
    /** The form's title. */
    public const string TITLE = 'Send the sign-in link';

    /** The field of the child's email, which tells the press it was sent from this form. */
    public const string EMAIL = 'email';

    /**
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  UrlGenerator  $urls  The press.
     * @param  PlanPeoplePages  $pages  The page it leads back to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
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
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $personId): Response
    {
        $own = PlanPeoplePages::own($request);
        $form = PlanPeoplePages::personForm($personId);

        return new Response($this->views->make('portal.membership.sendSetUpLink', [
            'layout' => $own ? 'layouts.portal' : 'layouts.admin',
            'back' => $this->pages->backTo($request, $membershipId),
            'action' => $this->urls->route(($own ? 'portal.membership' : 'admin.memberships').'.people.sendAgain', ['membershipId' => $membershipId, 'personId' => $personId]),
            'form' => $form,
            'key' => $this->keys->forForm($request, $form),
            'faults' => FormFaults::fromSession($request->session()),
        ])->render());
    }
}
