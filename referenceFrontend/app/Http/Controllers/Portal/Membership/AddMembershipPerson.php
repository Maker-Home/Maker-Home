<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\AddMembershipPersonRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\MembershipInvitation;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanPeoplePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/people`, and the admin's `POST /admin/memberships/{membershipId}/people`:
 * Add a person, or Send again beside an invited adult (docs/design.md MEM-2, D271, `addMembershipPerson`). A child
 * is on the plan at once; an adult is sent an invitation, and one sent before goes again with a new time. The
 * form sends its key once, so the same press made twice adds one person. The API asks an admin for a recent
 * reauthentication, so the first answer may draw the dialog that confirms it is you. Back to the page it came
 * from, which says what was done, or shows the API's refusal above the form with what was typed. Send again names
 * its invitation ({@see PlanPeoplePages::INVITATION_FIELD}), so its refusal, and the key kept after an unsure
 * one, are its own and not Add a person's.
 */
final readonly class AddMembershipPerson
{
    /** The hidden field of Send again beside an invitation. */
    public const string AGAIN_FIELD = 'again';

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
     * @param  Request  $request  The form: the legal name, the email and the age group.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->pages->backTo($request, $membershipId);
        $name = trim((string) $request->string('legalName'));
        $email = trim((string) $request->string('email'));
        $band = $request->input('ageBand');
        $body = new AddMembershipPersonRequest($name, filter_var($band, FILTER_VALIDATE_INT) === false ? -1 : (int) $band, $email === '' ? Omitted::Field : $email);
        $key = $request->input(IdempotencyKeys::FIELD);
        $added = $this->api->addMembershipPerson($membershipId, $body, is_string($key) && preg_match('/^[0-9a-f]{32}$/', $key) === 1 ? $key : null);
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addMembershipPerson', PlanPeoplePages::addForm($request), $backTo, ['membershipId' => $membershipId]);
        }
        $invited = $email !== '' && in_array(strtolower($email), array_map(static fn (MembershipInvitation $invitation): string => strtolower($invitation->email), $added->invitations ?? []), true);
        $done = match (true) {
            $request->boolean(self::AGAIN_FIELD) => 'The invitation to '.$name.' is sent again.',
            $invited => $name.' is invited. They join the plan when they accept.',
            default => $name.' is on the plan.',
        };

        return $this->outcome->done($request, $backTo, $done);
    }
}
