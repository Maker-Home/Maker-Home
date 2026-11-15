<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * What the program in a piece of hardware said of itself on its last stamped call (docs/design.md
 * INT-14): the first product of its `User-Agent`. Text the caller chose, shown as it is, and never a
 * judgment of the program.
 */
final readonly class HardwareSaysItIs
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
