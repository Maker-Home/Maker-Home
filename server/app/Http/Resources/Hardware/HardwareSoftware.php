<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * The software a piece of hardware runs, as it said of itself on its last stamped call (docs/design.md
 * INT-14): the first product of its `User-Agent`. Text the caller chose, shown as it is, and never a
 * judgment of the software.
 */
final readonly class HardwareSoftware
{
    /**
     * @param  string  $name  The name it stated.
     * @param  ?string  $version  The version it stated beside its name; null where it stated none.
     */
    public function __construct(
        public string $name,
        public ?string $version,
    ) {}
}
