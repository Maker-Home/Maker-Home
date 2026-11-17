<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignMembershipRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/memberships`: assign the person the path names a sponsored membership, without charge (docs/design.md MEM-11,
 * assignMembership), with a reason and an end date where there is one. The API asks for a
 * recent reauthentication, so the first answer may draw the dialog that confirms it is you over the page, and
 * its one answer sends the kept form again. The form carries the idempotency key its page drew, and
 * the sending after the reauthentication carries the same, so a second press, a retry after an unsure answer and the sending
 * again are each answered with the first membership and assign no second one (API-4, R64).
 */
final readonly class AssignMembership
{
    /** The form's name on its page. */
    public const string FORM = 'assign';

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
        foreach (['planId', 'reason', 'endsOn'] as $field) {
            $value = $request->input($field);
            $input[$field] = is_string($value) ? $value : '';
        }
        $backTo = $this->urls->route('admin.people.memberships.create', ['personId' => $personId]);
        $assigned = $this->api->assignMembership(new AssignMembershipRequest(
            $personId,
            $input['planId'],
            true,
            $input['reason'],
            $input['endsOn'] === '' ? null : $input['endsOn'],
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignMembership', self::FORM, $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.memberships.show', ['membershipId' => $assigned->id]), 'The membership was assigned.');
    }
}
