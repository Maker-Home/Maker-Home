<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PathRecordResolver;
use App\Models\Services\ServiceHolding;

/**
 * Resolves `serviceHoldingId` in a path (docs/design.md SEC-10): a holding of an extra service, by its
 * public id, whatever it stands at. Whether the caller may reach it is the permission function's, asked
 * next, through its holder.
 */
final readonly class ServiceHoldingPathResolver implements PathRecordResolver
{
    /**
     * @param  ServiceHoldingReader  $holdings  The holdings.
     */
    public function __construct(private ServiceHoldingReader $holdings) {}

    /**
     * The holding an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ServiceHolding
    {
        return $this->holdings->find($value);
    }
}
