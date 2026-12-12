<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Contracts\PathRecordResolver;
use App\Enums\Catalogue\HardwareType;

/**
 * Resolves `hardwareType` in a path (docs/design.md D38, HW-15): a type of hardware, by its key. A key the
 * catalogue does not hold is not found. A type is the same for every caller and no record.
 */
final readonly class HardwareTypePathResolver implements PathRecordResolver
{
    /**
     * The type a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?HardwareType
    {
        return HardwareType::tryFrom($value);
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
