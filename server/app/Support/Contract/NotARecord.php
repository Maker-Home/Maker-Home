<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a request whose value looks like an id but names no record the step that resolves the input's
 * ids looks for (docs/design.md API-1): the id of a flow, such as a sign-in link's opening or a passkey's
 * set-up, which the operation's own code reads. The reason says why.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class NotARecord
{
    /**
     * @param  string  $field  The field, by its full path with `*` for an item of a list: `openingId`.
     * @param  string  $reason  Why its value is no record.
     */
    public function __construct(
        public string $field,
        public string $reason,
    ) {}
}
