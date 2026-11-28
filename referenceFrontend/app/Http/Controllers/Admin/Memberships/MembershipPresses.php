<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RefererPage;
use App\Support\Admin\Relationships;
use App\Support\Api\OperationPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What every press of a membership's page asks before it is sent (docs/design.md MEM-6, MEM-9, MEM-11, PAY-73,
 * {@see ShowMembership}): the page it comes back to, as it was opened, so its way back and its sentence are
 * kept; and whether the person is known not to be allowed the press, so it is refused before anything is
 * sent, as the control the page drew disabled would not have sent it.
 */
final readonly class MembershipPresses
{
    /**
     * @param  ApiClient  $api  The API, for the membership's person where a relationship may give the press.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  UrlGenerator  $urls  The membership's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The membership's page a press comes back to: as the press's Referer gives it, its query and so the page
     * it was opened from kept, where the press was made on it; the page's own address otherwise.
     *
     * @param  Request  $request  The press.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function backTo(Request $request, string $membershipId): string
    {
        $page = $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);

        return RefererPage::at($request, $page) ?? $page;
    }

    /**
     * Whether the person is known not to be allowed the press ({@see CurrentPerson::knownNotPermitted()}): the
     * token in use was read, and neither its permissions nor what the person is to the membership give the
     * call. Where the call is built in for a relationship the membership's read does not show, as its payer
     * (`Payer`), nothing is known and the press is sent: the check is never stricter than the server's. Otherwise
     * the membership is read for its person only where the permissions alone do not give the call, since the
     * page names the person their own (`Own`) as the server does; where it cannot be read, nothing is known,
     * and the press is sent for the server to answer.
     *
     * @param  string  $operation  The operation's id, as the client names its method.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function knownNotPermitted(string $operation, string $membershipId): bool
    {
        if (! $this->access->knownNotPermitted($operation)) {
            return false;
        }
        // A relationship the read does not show, as the membership's payer where it is not its person, may give the
        // call: nothing is known then, and the server decides.
        foreach (OperationPermission::builtInFor($operation) as $holder) {
            if ($holder instanceof Relationship && $holder !== Relationship::Own) {
                return false;
            }
        }
        $membership = $this->api->readMembership($membershipId);

        return ! $membership instanceof Refusal && $this->access->knownNotPermitted($operation, Relationships::named($this->access->id(), [Relationship::Own->value => [$membership->person->id]]));
    }
}
