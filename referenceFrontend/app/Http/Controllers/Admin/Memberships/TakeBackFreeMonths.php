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
 * `POST /admin/memberships/{membershipId}/freeMonthGrants/{freeMonthGrantId}/takeBack`: Take back, on a
 * grant of free months none of whose months is used (docs/design.md PAY-73, revokeFreeMonthGrant). The
 * press goes with the grant's version tag as the page read it ({@see RecordTags}); a grant changed since,
 * or one a renewal has used a month of by then, is refused in the server's words, drawn in the grant's
 * row. One taken back already is answered as it stands, so the same press made twice is one.
 */
final readonly class TakeBackFreeMonths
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
     * The name of a grant's form on the membership's page, as its refusal names it.
     *
     * @param  string  $freeMonthGrantId  The grant.
     */
    public static function form(string $freeMonthGrantId): string
    {
        return 'takeBack-'.$freeMonthGrantId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries the grant's version tag.
     * @param  string  $membershipId  The membership's id, from the path.
     * @param  string  $freeMonthGrantId  The grant's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $freeMonthGrantId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'revokeFreeMonthGrant', self::form($freeMonthGrantId), $backTo);
        }
        $taken = $this->api->revokeFreeMonthGrant($freeMonthGrantId, $etag);
        if ($taken instanceof Refusal) {
            return $this->outcome->refused($request, $taken, 'revokeFreeMonthGrant', self::form($freeMonthGrantId), $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The free months were taken back.');
    }
}
