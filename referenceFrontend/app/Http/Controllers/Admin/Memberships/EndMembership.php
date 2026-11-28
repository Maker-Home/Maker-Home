<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\EndMembershipRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/end`: end a membership before the end it has, one an admin
 * assigned or one paid for (docs/design.md MEM-9, MEM-11, W-13 step 3, endMembership), at once or from a
 * later last day, with a reason for admins only. It is what undoes an assignment made by mistake, a
 * second one among them, and what ends a paid membership whose renewal is on hold. No money moves: a
 * refund is its own act. The API asks for a recent reauthentication, so the first answer may draw the
 * dialog that confirms it is you over the page, and its one answer sends the kept form again. One the
 * import source is in charge of, and a last day after the end it has, are refused, in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 * A person known not to be allowed the press is refused before anything is sent ({@see MembershipPresses}), and the
 * press comes back to the membership's page as it was opened.
 */
final readonly class EndMembership
{
    /** The form's name on the membership's page. */
    public const string FORM = 'end';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MembershipPresses  $presses  The page the press comes back to, and whether the person is known not to be allowed it.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private MembershipPresses $presses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `reason` and an optional `endsOn`.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->presses->backTo($request, $membershipId);
        if ($this->presses->knownNotPermitted('endMembership', $membershipId)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $lastDay = FormInput::filled($request, 'endsOn');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endMembership', self::FORM, $backTo);
        }
        $ended = $this->api->endMembership($membershipId, new EndMembershipRequest(FormInput::text($request, 'reason'), $lastDay ?? Omitted::Field), $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endMembership', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, $lastDay === null ? 'The membership was ended.' : 'The membership will end after its new last day.');
    }
}
