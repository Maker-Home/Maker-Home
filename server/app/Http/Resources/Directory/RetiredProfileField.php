<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

/**
 * A field the organization defined, as it was retired (docs/design.md MEM-13): its key, which stays
 * taken, and how many people's values of it were removed with it.
 */
final readonly class RetiredProfileField
{
    /**
     * @param  string  $key  Its key, never used again.
     * @param  int  $valuesRemoved  How many people's values of it were removed as it was retired; none where it had none, or was retired already.
     */
    public function __construct(
        public string $key,
        public int $valuesRemoved,
    ) {}
}
