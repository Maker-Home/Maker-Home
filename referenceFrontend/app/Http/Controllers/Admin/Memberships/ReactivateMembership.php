<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/keep`: take a membership's cancellation back for its payer, until
 * its last day has passed (docs/design.md MEM-9, `reactivateMembership`), so it renews as before. The API asks
 * an admin for a recent reauthentication, so the first answer may draw the dialog that confirms it is you,
 * and its one answer sends the kept form again. One not canceled is answered as it stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 * A person known not to be allowed the press is refused before anything is sent ({@see MembershipPresses}), and the
 * press comes back to the membership's page as it was opened.
 */
final readonly class ReactivateMembership
{
    /** The form's name on the membership's page. */
    public const string FORM = 'keepMembership';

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
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->presses->backTo($request, $membershipId);
        if ($this->presses->knownNotPermitted('reactivateMembership', $membershipId)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'reactivateMembership', self::FORM, $backTo);
        }
        $kept = $this->api->reactivateMembership($membershipId, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'reactivateMembership', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'The membership is kept. It renews as before.');
    }
}
