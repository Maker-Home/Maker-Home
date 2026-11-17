<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/people/{personId}/remove`, and the admin's at the same address under
 * `/admin`: Remove beside a person on the plan (docs/design.md MEM-2, `removeMembershipPerson`). Today is their last
 * day on it, and they are told. The API asks an admin for a recent reauthentication. Back to the page it came from.
 */
final readonly class RemoveMembershipPerson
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
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $personId): RedirectResponse
    {
        $backTo = $this->pages->backTo($request, $membershipId);
        $removed = $this->api->removeMembershipPerson($membershipId, $personId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeMembershipPerson', PlanPeoplePages::FORM, $backTo, ['membershipId' => $membershipId, 'personId' => $personId]);
        }

        return $this->outcome->done($request, $backTo, 'They are no longer on the plan. Today is their last day on it, and they have been told.');
    }
}
