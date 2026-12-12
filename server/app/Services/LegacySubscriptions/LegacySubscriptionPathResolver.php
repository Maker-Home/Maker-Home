<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\PathRecordResolver;
use App\Models\LegacySubscriptions\LegacySubscription;

/**
 * Resolves `legacySubscriptionId` in a path (docs/design.md SEC-10): a legacy subscription, by its public
 * id. Whether the caller may reach it, as the person it pays for or by a relationship to them (PRM-15), is
 * the permission function's, asked next.
 */
final readonly class LegacySubscriptionPathResolver implements PathRecordResolver
{
    /**
     * The subscription an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?LegacySubscription
    {
        return LegacySubscription::query()->where('public_id', $value)->first();
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
