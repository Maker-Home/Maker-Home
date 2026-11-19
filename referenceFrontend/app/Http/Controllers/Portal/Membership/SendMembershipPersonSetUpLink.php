<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipPerson;
use App\ApiClient\MembershipPersonState;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SendMembershipPersonSetUpLinkRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/people/{personId}/setUpLinks`, and the admin's at the same address under
 * `/admin`: Send again beside a person who has not signed in (docs/design.md MEM-2, D273,
 * `sendMembershipPersonSetUpLink`), with an email address where one is typed, to give them one or put it in place of
 * one nobody confirmed. The form sends its key once. The API asks an admin for a recent reauthentication. Back to
 * the page it came from, which says the link is sent, or that the person has signed in already.
 */
final readonly class SendMembershipPersonSetUpLink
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
     * @param  Request  $request  The form: an email, where one is typed.
     * @param  string  $membershipId  The membership's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $personId): RedirectResponse
    {
        $backTo = $this->pages->backTo($request, $membershipId);
        $email = trim((string) $request->string('email'));
        $key = $request->input(IdempotencyKeys::FIELD);
        $sent = $this->api->sendMembershipPersonSetUpLink($membershipId, $personId, new SendMembershipPersonSetUpLinkRequest($email === '' ? Omitted::Field : $email), is_string($key) && preg_match('/^[0-9a-f]{32}$/', $key) === 1 ? $key : null);
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendMembershipPersonSetUpLink', PlanPeoplePages::personForm($personId), $backTo, ['membershipId' => $membershipId, 'personId' => $personId]);
        }
        $person = array_values(array_filter($sent->people ?? [], static fn (MembershipPerson $person): bool => $person->person->id === $personId))[0] ?? null;

        return $this->outcome->done($request, $backTo, $person?->state === MembershipPersonState::SignedIn
            ? 'They have signed in already, so nothing was sent.'
            : 'The link to set up their sign-in is sent.');
    }
}
