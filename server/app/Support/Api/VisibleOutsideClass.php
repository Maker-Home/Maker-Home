<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PersonRecordVisibility;

/**
 * A field of a person that may be given to a caller who does not see its visibility class, where the
 * record read for that caller says so ({@see PersonRecordVisibility}), on the property of the resource class
 * that carries the field (docs/design.md SEC-10, EVT-1): what a roster shows of a person, given to the
 * instructor whose student they are. The contract writes the words as the field's `x-visibleOutsideClass`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class VisibleOutsideClass
{
    /**
     * @param  string  $words  To whom else the field is given, as the contract says it.
     */
    public function __construct(public string $words) {}
}
