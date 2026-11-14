<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}`: one membership (docs/design.md MEM-6, MEM-11, readMembership):
 * its plan, its dates, its standing as the API derives it, why an admin assigned it where one did and
 * why one ended it early where one did. A membership that covers a household is answered as its payer's
 * (R207), so the page names the household and the person who pays for it. While the import source is in
 * charge of its dates and standing they are shown read-only, with the reason and when the source last
 * brought it (MIG-25, MIG-29). A holder of the permission to assign memberships is offered the form that
 * ends an assigned one ({@see EndMembership}), which is how a wrong assignment is undone.
 */
final readonly class ShowMembership
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(string $membershipId): Response
    {
        $membership = $this->api->readMembership($membershipId);
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', 'Membership');
        }

        return new Response($this->views->make('admin.memberships.show', [
            'membership' => $membership,
            'mayEnd' => $membership->assignment !== null && $membership->inChargeElsewhere !== true && $this->access->holds(PermissionKey::MembersMembershipAssign),
        ])->render());
    }
}
