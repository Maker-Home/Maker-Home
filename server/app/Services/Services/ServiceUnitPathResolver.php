<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PathRecordResolver;
use App\Models\Services\ServiceUnit;

/**
 * Resolves `serviceUnitId` in a path (docs/design.md SEC-10): a unit of an extra service, by its public
 * id, retired or not. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class ServiceUnitPathResolver implements PathRecordResolver
{
    /**
     * @param  ServiceUnits  $units  The units.
     */
    public function __construct(private ServiceUnits $units) {}

    /**
     * The unit an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ServiceUnit
    {
        return $this->units->find($value);
    }
}
