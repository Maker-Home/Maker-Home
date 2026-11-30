<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a request that names an entry of a catalogue the code holds, the same for every caller, and no
 * record (docs/design.md API-1): an operation by its id. The request's own rules check it against the
 * catalogue, and the step that resolves the input's ids looks for nothing.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class CatalogueId
{
    /**
     * @param  string  $field  The field, by its full path: `operationId`.
     */
    public function __construct(
        public string $field,
    ) {}
}
