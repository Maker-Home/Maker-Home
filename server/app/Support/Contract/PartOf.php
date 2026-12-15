<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a request that names a part of another record the call names, by its path or by another field of
 * its input (docs/design.md API-1): a line of the invoice of the path, a pricing level of the session the body
 * names, a picture of the item of the path. The part is found only within that record, which the operation's
 * own code reads, and an id that is no part of it is answered by that code as one that names nothing.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class PartOf
{
    /**
     * @param  string  $field  The part's field, by its full path with `*` for an item of a list: `lines.*.lineId`.
     * @param  string  $parent  The record it is a part of: a path parameter or a field of the input, `invoiceId`.
     */
    public function __construct(
        public string $field,
        public string $parent,
    ) {}
}
