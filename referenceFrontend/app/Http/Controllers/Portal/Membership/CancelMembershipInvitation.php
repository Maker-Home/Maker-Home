<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/invitations/{membershipInvitationId}/remove`, and the admin's at the same
 * address under `/admin`: Remove beside an invited adult (docs/design.md MEM-2, `cancelMembershipInvitation`). Its
 * link stops working and its place is free again. Back to the page it came from.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class CancelMembershipInvitation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PlanPeoplePages  $pages  The page it came from.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PlanPeoplePages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $membershipId  The membership's id, from the path.
     * @param  string  $membershipInvitationId  The invitation's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $membershipInvitationId): RedirectResponse
    {
        $backTo = $this->pages->backTo($request, $membershipId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelMembershipInvitation', PlanPeoplePages::FORM, $backTo);
        }
        $canceled = $this->api->cancelMembershipInvitation($membershipInvitationId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelMembershipInvitation', PlanPeoplePages::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The invitation is canceled, and its link no longer works.');
    }
}
