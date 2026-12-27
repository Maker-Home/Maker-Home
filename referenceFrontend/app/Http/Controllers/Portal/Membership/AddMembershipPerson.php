<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\AddMembershipPersonRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\MembershipInvitation;
use App\ApiClient\MembershipInvitationList;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\WholeList;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/people`, and the admin's `POST /admin/memberships/{membershipId}/people`:
 * Add a person, from its form ({@see ShowAddMembershipPerson}), or Send again beside an invited adult (MEM-2, `addMembershipPerson`). A child
 * is on the plan at once; an adult is sent an invitation, and one sent before goes again with a new time. The
 * form sends its key once, so the same press made twice adds one person. The API asks an admin for a recent
 * reauthentication, so the first answer may draw the dialog that confirms it is you. Back to the page the card
 * stands on, its card drawn again with the person added, or its notice saying the invitation was sent; a refusal of Add a person draws its form again with the API's words
 * and what was typed, and a refusal of Send again is shown on the card. Send again names
 * its invitation ({@see PlanPeoplePages::INVITATION_FIELD}), so its refusal, and the key kept after an unsure
 * one, are its own and not Add a person's.
 */
final readonly class AddMembershipPerson
{
    /** The hidden field of Send again beside an invitation. */
    public const string AGAIN_FIELD = 'again';

    /**
     * @param  PlanPeoplePages  $pages  The page it came from.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form that adds a person, for its refusal.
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
     * @param  Request  $request  The form: the legal name, the email and the age group.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->pages->backTo($request, $membershipId);
        $form = PlanPeoplePages::addForm($request);
        // The card's own Send again of an invitation is refused on the card; the form that adds a person, drawn again.
        $refusedTo = $form === PlanPeoplePages::FORM ? $this->urls->route((PlanPeoplePages::own($request) ? 'portal.membership' : 'admin.memberships').'.people.new', ['membershipId' => $membershipId]) : $backTo;
        $name = trim((string) $request->string('legalName'));
        $email = trim((string) $request->string('email'));
        $band = $request->input('ageBand');
        $body = new AddMembershipPersonRequest($name, filter_var($band, FILTER_VALIDATE_INT) === false ? -1 : (int) $band, $email === '' ? Omitted::Field : $email);
        $key = $request->input(IdempotencyKeys::FIELD);
        $added = $this->api->addMembershipPerson($membershipId, $body, is_string($key) && preg_match('/^[0-9a-f]{32}$/', $key) === 1 ? $key : null);
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addMembershipPerson', $form, $refusedTo, ['membershipId' => $membershipId]);
        }
        $invited = $email !== '' && $this->invited($membershipId, $email);

        // An invitation sent, or sent again, goes elsewhere and is said; a person added is in view on the card.
        return $request->boolean(self::AGAIN_FIELD) || $invited
            ? $this->outcome->done($request, $backTo, 'Invitation sent')
            : $this->outcome->shown($request, $backTo, PlanPeoplePages::PART);
    }

    /**
     * Whether the plan holds an invitation to an address, as its list of invitations, read whole, gives them: an adult
     * added with an address is invited, while a child is added at once.
     *
     * @param  string  $membershipId  The membership.
     * @param  string  $email  The address typed.
     */
    private function invited(string $membershipId, string $email): bool
    {
        $first = $this->api->listMembershipInvitations($membershipId);
        $every = WholeList::after($first, fn (string $cursor): MembershipInvitationList|Refusal => $this->api->listMembershipInvitations($membershipId, $cursor), static fn (MembershipInvitationList $page): array => [$page->items, $page->nextCursor]);

        return ! $every instanceof Refusal && in_array(strtolower($email), array_map(static fn (MembershipInvitation $invitation): string => strtolower($invitation->email), $every), true);
    }
}
