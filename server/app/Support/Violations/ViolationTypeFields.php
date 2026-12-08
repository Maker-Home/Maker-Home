<?php

declare(strict_types=1);

namespace App\Support\Violations;

/**
 * The fields of a violation type as an admin sends them (docs/design.md VIO-1): each null where it is left as
 * it is, for a change, or to its own start, for a new type. A text that may be empty is an empty string where
 * it is cleared.
 */
final readonly class ViolationTypeFields
{
    /**
     * @param  ?string  $name  Its name.
     * @param  ?string  $description  Its description; an empty string clears it.
     * @param  ?int  $points  Its points.
     * @param  ?int  $countsForDays  How many days a violation of it counts.
     * @param  ?bool  $personIsTold  Whether the person is told.
     * @param  ?string  $usualConsequence  What usually follows; an empty string clears it.
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public ?int $points = null,
        public ?int $countsForDays = null,
        public ?bool $personIsTold = null,
        public ?string $usualConsequence = null,
    ) {}
}
