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
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/people/{personId}/set-up-links`, and the admin's at the same address under
 * `/admin`: Send again beside a person who has not signed in (docs/design.md MEM-2, D273,
 * `sendMembershipPersonSetUpLink`), with an email address where one is typed, to give a child added with none
 * one, from the form that asks it ({@see ShowSendSetUpLink}), which a refusal goes back to. The form sends its key
 * once. The API asks an admin for a recent reauthentication. Back to the page it came from, whose notice says the
 * link is sent, or that nothing was sent where the person has signed in already.
 */
final readonly class SendMembershipPersonSetUpLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PlanPeoplePages  $pages  The page it came from.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's own page, where a refusal of a press sent from it is drawn.
     */
    public function __construct(
        private ApiClient $api,
        private PlanPeoplePages $pages,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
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
            $form = $request->has(ShowSendSetUpLink::EMAIL) ? $this->urls->route((PlanPeoplePages::own($request) ? 'portal.membership' : 'admin.memberships').'.people.sendAgainForm', ['membershipId' => $membershipId, 'personId' => $personId]) : $backTo;

            return $this->outcome->refused($request, $sent, 'sendMembershipPersonSetUpLink', PlanPeoplePages::personForm($personId), $form, ['membershipId' => $membershipId, 'personId' => $personId]);
        }
        $person = array_values(array_filter($sent->people ?? [], static fn (MembershipPerson $person): bool => $person->person->id === $personId))[0] ?? null;

        return $this->outcome->done($request, $backTo, $person?->state === MembershipPersonState::SignedIn ? 'Nothing sent' : 'Link sent');
    }
}
