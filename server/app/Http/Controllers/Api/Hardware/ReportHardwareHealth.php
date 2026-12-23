<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Enums\AddressVoucher;
use App\Http\Requests\Hardware\ReportHardwareHealthRequest;
use App\Services\Hardware\HardwareHealth;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Report the calling hardware's health (HW-15, HW-7): every fault it has now, each a code, a part and one
 * line of text, which replaces its last report whole; an empty list says it is well. The report may also say
 * what the piece shows and since when (HW-14), kept with it. A fault of the update while an order to run a
 * release stands is kept with that order, so the answer that says the update was not taken still gives it
 * once the piece has cleared it. It takes no permission, and only a key tied to a piece of hardware reports
 * by it, so it is public and its own code refuses a call that brought no key: a key tied to no piece is
 * answered as not found. The report is kept with no audit entry and moves nothing but the report and the
 * order's fault; a call with the piece's key is stamped as any of its calls is. It is answered with no body.
 * The port it takes hooks on is placed at the address the call came from, as the caller's address is settled
 * (SEC-54, SEC-60), never one it states: a call through the connector, or carried by a frontend, places none.
 */
final readonly class ReportHardwareHealth
{
    /**
     * @param  HardwareHealth  $health  Keeps the report.
     */
    public function __construct(private HardwareHealth $health) {}

    /**
     * @return ?Refusal Null for the empty answer, or a refusal with code `noCredential` for a call that
     *                  brought no key, `notFound` for a key tied to no piece of hardware, and `addressRefused`
     *                  or `invalidArgument` for a port the server may not call.
     */
    public function __invoke(ReportHardwareHealthRequest $request): ?Refusal
    {
        $details = AddressDetails::of($request);
        $straight = $details->throughConnector || $details->vouchedBy === AddressVoucher::FrontendKey ? null : $details->callerAddress();

        return $this->health->report(Caller::of($request), $request->faults(), $request->hookPort(), $straight, $request->showing());
    }
}
