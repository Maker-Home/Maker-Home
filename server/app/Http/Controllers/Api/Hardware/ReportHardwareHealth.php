<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ReportHardwareHealthRequest;
use App\Services\Hardware\HardwareHealth;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Report the calling hardware's health (docs/design.md HW-15, R520): every fault it has now, each a code, a
 * part and one line of text, which replaces its last report whole; an empty list says it is well. The
 * reference reader sends it with each heartbeat and at once when a fault begins or clears. The Hardware page
 * shows each fault, and a fault of the update while an order to run a release stands is kept with that
 * order, so the answer that says the update was not taken still gives it once the reader has cleared it.
 *
 * It takes no permission, and only a key tied to a piece of hardware reports by it, so it is public and its
 * own code refuses a call that brought no key, as the two reads a piece makes of its release are: a key tied
 * to no piece is answered as not found. The report is kept with no audit entry and moves nothing but the
 * report and the order's fault; a call with the piece's key is stamped as any of its calls is. It is answered
 * with no body.
 */
final readonly class ReportHardwareHealth
{
    /**
     * @param  HardwareHealth  $health  Keeps the report.
     */
    public function __construct(private HardwareHealth $health) {}

    /**
     * Keep the report.
     *
     * @param  ReportHardwareHealthRequest  $request  The faults.
     * @return ?Refusal Null for the empty answer, or a refusal with code `noCredential` for a call that
     *                  brought no key and `notFound` for a key tied to no piece of hardware.
     */
    public function __invoke(ReportHardwareHealthRequest $request): ?Refusal
    {
        return $this->health->report(Caller::of($request), $request->faults());
    }
}
