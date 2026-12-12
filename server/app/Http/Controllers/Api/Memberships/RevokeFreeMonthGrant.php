<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\FreeMonthGrant as FreeMonthGrantResource;
use App\Models\Memberships\FreeMonthGrant;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\FreeMonthGrantResources;
use App\Services\Memberships\FreeMonthService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take back free months given to a membership (docs/design.md PAY-73): a grant none of whose months a renewal
 * has used is taken back whole, kept on record and marked, and gives no month from then on. One with a month
 * used is refused. Taking back gives nothing to anyone. One taken back already is answered as it stands.
 *
 * An integration key given the permission takes one back as an admin does (API-22), and the grant names the key.
 */
final readonly class RevokeFreeMonthGrant
{
    /**
     * @param  FreeMonthService  $grants  Takes it back.
     * @param  FreeMonthGrantResources  $resources  The grant as the list gives it.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private FreeMonthService $grants,
        private FreeMonthGrantResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Take it back.
     *
     * @param  Request  $request  The caller.
     * @param  FreeMonthGrant  $freeMonthGrantId  The grant the path named.
     * @return FreeMonthGrantResource|Refusal The grant as it now stands. A refusal with code `freeMonthsUsed` for one with a month
     *                                        used, `unavailable` while a run of the payer's account holds it past the wait, and
     *                                        `noCredential` for a caller who is neither a person on file nor a key.
     */
    public function __invoke(Request $request, FreeMonthGrant $freeMonthGrantId): FreeMonthGrantResource|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $grant = $this->grants->takeBack($freeMonthGrantId, $by);

        return $grant instanceof Refusal ? $grant : $this->resources->one($grant);
    }
}
