<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Contracts\Includes\RecordIncludeName;
use App\Support\Api\ResponseWriter;

/**
 * A field of a record that its read carries only for a call that sent `include` (docs/design.md API-25,
 * R579): what was given, what may be, and what waits. `#[IncludeDependent(PersonInclude::class)]`.
 *
 * Its PHP type is nullable, and it is null unless the call sent `include`. The answer writer
 * ({@see ResponseWriter}) leaves it out while it is null and in every row of a list; the contract never
 * lists it as required, and writes a map of what was given (`array<string, object>`) as the named schema
 * of the record's name with `Included` after it, whose properties are the includes of the enum named.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class IncludeDependent
{
    /**
     * @param  class-string<RecordIncludeName>  $names  The enum of the record's includes.
     */
    public function __construct(public string $names) {}
}
