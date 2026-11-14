<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignMembershipRequest;
use App\ApiClient\AssignMembershipRequestKind;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/memberships`: assign the person the path names a membership without an invoice (docs/design.md MEM-11,
 * assignMembership), of a kind, with a reason and an end date where there is one. The API asks for a
 * recent fresh proof, so the first answer may send the browser to give one, and the form is sent again
 * from the page it comes back to. A kind not in the contract's list cannot be sent, and is answered
 * here as the API answers a malformed field.
 */
final readonly class AssignMembership
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The membership's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $input = [];
        foreach (['planId', 'kind', 'reason', 'endsOn'] as $field) {
            $value = $request->input($field);
            $input[$field] = is_string($value) ? $value : '';
        }
        $backTo = $this->urls->route('admin.people.memberships.create', ['personId' => $personId]);
        $kind = AssignMembershipRequestKind::tryFrom($input['kind']);
        if ($kind === null) {
            $refusal = new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was entered needs another look.', 'The frontend could not send a kind that is not in the list.', ['kind' => 'Choose what kind of membership it is.']));

            return $this->outcome->refused($request, $refusal, 'assignMembership', 'assign', $backTo);
        }
        $assigned = $this->api->assignMembership(new AssignMembershipRequest(
            $personId,
            $input['planId'],
            $kind,
            $input['reason'],
            $input['endsOn'] === '' ? null : $input['endsOn'],
        ));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignMembership', 'assign', $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.memberships.show', ['membershipId' => $assigned->id]), 'The membership was assigned.');
    }
}
