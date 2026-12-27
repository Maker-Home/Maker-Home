<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Charges;

use App\Http\Requests\Charges\ReadChargeRequest;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Payments\Charge;
use App\Services\Includes\IncludeReader;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;

/**
 * Read a charge (PAY-16): where it stands and, once it is settled, the payment it made or why it failed. A client
 * that ordered one reads it until it is settled. A payer reads their own; who else may is the permission function's
 * (PRM-15).
 *
 * A caller names in `include` what to give beside it (API-25): its lines, what it pays, the first page of
 * listChargeLines. The answer then carries `included`, `includable` and `includeWaiting`; without `include` the
 * charge alone is answered.
 */
final readonly class ReadCharge
{
    /**
     * @param  PaymentsReader  $reader  The charge as it stands.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private PaymentsReader $reader,
        private IncludeReader $includes,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadChargeRequest  $request  The includes named, and the caller.
     * @param  Charge  $chargeId  The charge the path named.
     */
    public function __invoke(ReadChargeRequest $request, Charge $chargeId): PaymentsCharge
    {
        $answer = PaymentsCharge::of($this->reader->chargeView($chargeId));

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $chargeId, $chargeId->publicId(), $request->includes())) : $answer;
    }
}
