<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\LegacySubscriptions\ReadLegacySubscription;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionResource;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Refusal;

/**
 * A subscription a payment company runs itself, as its read gives it, built again under the locks each change
 * of it takes ({@see LegacySubscriptionChanges::locked()}), for the check of a write's `If-Match`
 * (docs/design.md API-26, MIG-32): the lock its reports are taken under, then its row, then what
 * {@see ReadLegacySubscription} answers. While a report holds the lock past the wait, it is answered as it is
 * read now, and the change, which waits for the same lock, is refused as busy. Nothing to a caller without the
 * permission the read declares ({@see ReadPermission}).
 */
final readonly class LegacySubscriptionRecordResource implements PathRecordResource
{
    /** The path parameter that names a subscription. */
    public const string PARAMETER = 'legacySubscriptionId';

    /**
     * @param  LegacySubscriptionChanges  $changes  The subscription under its locks.
     * @param  LegacySubscriptionResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private LegacySubscriptionChanges $changes,
        private LegacySubscriptionResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the subscription's locks, and answer it as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the subscription among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?LegacySubscriptionResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof LegacySubscription || ! $this->reads->isGrantedFor($caller, ReadLegacySubscription::class, $named)) {
            return null;
        }
        $locked = $this->changes->locked($named);

        return $this->resources->of($locked instanceof Refusal ? ($named->fresh() ?? $named) : $locked);
    }
}
