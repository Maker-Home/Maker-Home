<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a request that names a record of a type another field of the request names (docs/design.md
 * API-1): a polymorphic id, such as a document's audience's record or a price's thing. The operation's own
 * code resolves it by its type, and the step that resolves the input's ids leaves it to that code.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class IdTypedBy
{
    /**
     * @param  string  $field  The id's field, by its full path with `*` for an item of a list: `audience.recordId`.
     * @param  string  $typeField  The field that names its type, by its full path: `audience.type`.
     */
    public function __construct(
        public string $field,
        public string $typeField,
    ) {}
}
