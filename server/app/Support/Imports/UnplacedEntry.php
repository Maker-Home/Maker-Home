<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * A record a run could not place (docs/design.md MIG-3): its kind at the source, the source's own
 * reference for it and why, so a person settles it and nothing is guessed.
 */
final readonly class UnplacedEntry
{
    /**
     * @param  string  $kind  The kind of record at the source.
     * @param  string  $sourceReference  The source's own reference for it.
     * @param  string  $reason  Why it could not be placed, for an admin.
     */
    public function __construct(
        public string $kind,
        public string $sourceReference,
        public string $reason,
    ) {}
}
