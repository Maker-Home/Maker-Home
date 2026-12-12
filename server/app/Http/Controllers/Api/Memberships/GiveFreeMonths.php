<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\GiveFreeMonthsRequest;
use App\Http\Resources\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\FreeMonthGrantResources;
use App\Services\Memberships\FreeMonthService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Give a membership free months, with a reason written for the member (docs/design.md PAY-73): each covers
 * one renewal, which is then charged nothing. Giving writes the grant and nothing else: nothing is charged,
 * raised or credited, and no day of the membership moves. The payer is told once. A membership that does not
 * renew, one lapsed or ended, and one that covers the caller or the maker of the key that calls are refused.
 *
 * An integration key given the permission gives them as an admin does (API-22), and the grant names the key.
 */
final readonly class GiveFreeMonths
{
    /**
     * @param  FreeMonthService  $grants  Gives them.
     * @param  FreeMonthGrantResources  $resources  The grant as the list gives it.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private FreeMonthService $grants,
        private FreeMonthGrantResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Give them.
     *
     * @param  GiveFreeMonthsRequest  $request  How many, and why.
     * @param  Membership  $membershipId  The membership the path named.
     * @return FreeMonthGrant|Refusal The grant. A refusal with code `membershipEnded` for a membership lapsed or
     *                                ended, `notRenewing` for one sponsored or canceled, `ownRecord` for one that
     *                                covers the caller or the maker of the key that calls, and `noCredential` for
     *                                a caller who is neither a person on file nor a key.
     */
    public function __invoke(GiveFreeMonthsRequest $request, Membership $membershipId): FreeMonthGrant|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $grant = $this->grants->grant($membershipId, $request->months(), $request->reason(), $by, null);

        return $grant instanceof Refusal ? $grant : $this->resources->one($grant);
    }
}
