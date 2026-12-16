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
 * `POST /admin/memberships/{membershipId}/free-month-grants/{freeMonthGrantId}/take-back`: Take back, on a
 * grant of free months none of whose months is used (docs/design.md PAY-73, revokeFreeMonthGrant). The
 * press goes with the grant's version tag as the page read it ({@see RecordTags}); a grant changed since,
 * or one a renewal has used a month of by then, is refused in the server's words, drawn in the grant's
 * row. One taken back already is answered as it stands, so the same press made twice is one.
 * A person known not to be allowed the press is refused before anything is sent ({@see MembershipPresses}), and the
 * press comes back to the membership's page as it was opened.
 */
final readonly class TakeBackFreeMonths
{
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
        $backTo = $this->presses->backTo($request, $membershipId);
        if ($this->presses->knownNotPermitted('revokeFreeMonthGrant', $membershipId)) {
            return $this->outcome->notPermitted($request, self::form($freeMonthGrantId), $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'revokeFreeMonthGrant', self::form($freeMonthGrantId), $backTo);
        }
        $taken = $this->api->revokeFreeMonthGrant($freeMonthGrantId, $etag);
        if ($taken instanceof Refusal) {
            return $this->outcome->refused($request, $taken, 'revokeFreeMonthGrant', self::form($freeMonthGrantId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowMembership::FROM_FREE_MONTHS);
    }
}
