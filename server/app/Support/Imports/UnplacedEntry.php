<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Support\PublicId;

/**
 * A record a run could not place, or a difference it listed beside one placed (docs/design.md MIG-3): its
 * kind at the source, the source's own reference for it and why, so a person settles it and nothing is
 * guessed; the person here it is about, where there is one; and whether an admin has since linked it.
 */
final readonly class UnplacedEntry
{
    /**
     * @param  string  $kind  The kind of record at the source.
     * @param  string  $sourceReference  The source's own reference for it.
     * @param  string  $reason  Why it could not be placed, for an admin.
     * @param  ?PublicId  $personId  The person here it is about; null for none.
     * @param  bool  $settled  Whether it is a person's record not placed that an admin has since linked by hand.
     */
    public function __construct(
        public string $kind,
        public string $sourceReference,
        public string $reason,
        public ?PublicId $personId = null,
        public bool $settled = false,
    ) {}
}
