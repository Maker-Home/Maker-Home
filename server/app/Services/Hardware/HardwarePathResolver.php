<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\PathRecordResolver;
use App\Models\Hardware\Hardware;

/**
 * Resolves `hardwareId` in a path (docs/design.md SEC-10, D38): a piece of hardware by its public id,
 * retired or not, so a retired piece can still be read. An id that names no piece is not found.
 */
final readonly class HardwarePathResolver implements PathRecordResolver
{
    /**
     * @param  HardwareService  $hardware  The hardware.
     */
    public function __construct(private HardwareService $hardware) {}

    /**
     * The piece an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Hardware
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $value) !== 1) {
            return null;
        }

        return $this->hardware->find($value);
    }
}
