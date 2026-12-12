<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\LegacySubscriptions\ReadHeldPayment;
use App\Http\Resources\LegacySubscriptions\HeldPayment as HeldPaymentResource;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A payment held for an admin, as its read gives it, built again under the locks an assignment takes
 * ({@see HeldPayments::locked()}), for the check of a write's `If-Match` (docs/design.md API-26, MIG-32): the
 * lock its subscription's reports are taken under, then its row, then what {@see ReadHeldPayment} answers.
 * While a report holds the lock past the wait, it is answered as it is read now, and the assignment, which
 * waits for the same lock, is refused as busy. Nothing to a caller without the permission the read declares
 * ({@see ReadPermission}).
 */
final readonly class HeldPaymentRecordResource implements PathRecordResource
{
    /** The path parameter that names a held payment. */
    public const string PARAMETER = 'heldPaymentId';

    /**
     * @param  HeldPayments  $held  The held payment under its locks, and the read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private HeldPayments $held,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the held payment's locks, and answer it as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the held payment among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?HeldPaymentResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof HeldPayment || ! $this->reads->isGrantedFor($caller, ReadHeldPayment::class, $named)) {
            return null;
        }

        return $this->held->getResource($this->held->locked($named) ?? $named->fresh() ?? $named);
    }
}
