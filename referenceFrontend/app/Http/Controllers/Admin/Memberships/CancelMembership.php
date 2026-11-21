<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/cancel`: cancel a membership for its payer (docs/design.md MEM-9,
 * `cancelMembership`): it runs to its last paid day and then ends, nothing more is charged and nothing is
 * refunded. The API asks an admin for a recent reauthentication, so the first answer may draw the dialog
 * that confirms it is you over the page, and its one answer sends the kept form again. One canceled already
 * is answered as it stands, so the same press made twice is one.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class CancelMembership
{
    /** The form's name on the membership's page, shared with keeping it. */
    public const string FORM = 'cancellation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The membership's page.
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
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelMembership', self::FORM, $backTo);
        }
        $canceled = $this->api->cancelMembership($membershipId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelMembership', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'The membership is canceled. It ends on '.MembershipWords::day($canceled->endsOn).', and it is not charged again.');
    }
}
