<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Charges\ReadCharge;
use App\Http\Requests\Charges\SettleChargeByHandRequest;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Payments\Charge;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use Illuminate\Http\Request;

/**
 * A charge as its read gives it, built again under every lock settling it by hand takes, in that write's order
 * ({@see ChargeWorker::lockToSettleByHand()}), for the check of a write's `If-Match` (docs/design.md API-26,
 * PAY-16): the lock the worker works a charge under, the locks of what the charge pays for and of its payer, as
 * the outcome the request states asks them, then the charge's own row, so that a payment company's report
 * cannot change the charge between the check and the write. Then what {@see ReadCharge} answers. While the
 * worker holds the charge's lock past the wait, the charge is answered as it is read now, and the settling,
 * which waits for the same lock, is refused. Nothing to a caller without the permission the read declares
 * ({@see ReadPermission}).
 */
final readonly class ChargeRecordResource implements PathRecordResource
{
    /** The path parameter that names a charge. */
    public const string PARAMETER = 'chargeId';

    /**
     * @param  ChargeWorker  $worker  The lock a charge is worked under.
     * @param  PaymentsReader  $reader  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  Request  $request  The write's request, which states whether the company took the charge.
     */
    public function __construct(
        private ChargeWorker $worker,
        private PaymentsReader $reader,
        private ReadPermission $reads,
        private Request $request,
    ) {}

    /**
     * Take the locks settling the charge by hand takes, and answer it as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the charge among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?PaymentsCharge
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Charge || ! $this->reads->isGrantedFor($caller, ReadCharge::class, $named)) {
            return null;
        }
        $locked = $this->worker->lockToSettleByHand($named, SettleChargeByHandRequest::statesTaken($this->request));

        return PaymentsCharge::of($this->reader->chargeView($locked ?? $named->fresh() ?? $named));
    }
}
