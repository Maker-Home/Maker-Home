<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PathRecordResolver;
use App\Models\Services\Service;

/**
 * Resolves `serviceId` in a path (docs/design.md SEC-10): an extra service, by its public id. Whether the
 * caller may reach it is the permission function's, asked next.
 */
final readonly class ServicePathResolver implements PathRecordResolver
{
    /**
     * @param  Services  $services  The services.
     */
    public function __construct(private Services $services) {}

    /**
     * The service an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Service
    {
        return $this->services->find($value);
    }
}
