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
 * `POST /admin/memberships/{membershipId}/resumeRenewal`: let a membership renew again whose last term
 * was refunded whole or voided whole (docs/design.md PAY-6, PAY-10, R567, resumeRenewal), once the admin
 * has decided the member goes on. The API asks for a recent reauthentication, so the first answer may
 * draw the dialog that confirms it is you over the page, and its one answer sends the kept form again. A
 * membership whose renewal is not on hold is answered as it stands, so the same press made twice is one.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ResumeRenewal
{
    /** The form's name on the membership's page. */
    public const string FORM = 'resumeRenewal';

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
            return $this->outcome->untagged($request, 'resumeRenewal', self::FORM, $backTo);
        }
        $resumed = $this->api->resumeRenewal($membershipId, $etag);
        if ($resumed instanceof Refusal) {
            return $this->outcome->refused($request, $resumed, 'resumeRenewal', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'Renewal is back on. The next term is billed at the next billing run.');
    }
}
