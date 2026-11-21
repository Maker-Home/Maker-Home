<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/keep`: take a membership's cancellation back for its payer, until
 * its last day has passed (docs/design.md MEM-9, `reactivateMembership`), so it renews as before. The API asks
 * an admin for a recent reauthentication, so the first answer may draw the dialog that confirms it is you,
 * and its one answer sends the kept form again. One not canceled is answered as it stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ReactivateMembership
{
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
            return $this->outcome->untagged($request, 'reactivateMembership', CancelMembership::FORM, $backTo);
        }
        $kept = $this->api->reactivateMembership($membershipId, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'reactivateMembership', CancelMembership::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'The membership is kept. It renews as before.');
    }
}
