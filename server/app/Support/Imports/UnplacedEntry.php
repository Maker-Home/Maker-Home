<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportLinkEnd;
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
     * @param  bool  $settled  Whether an admin has since settled it: a person's record not placed linked by
     *                         hand, or a record no longer given whose link an admin settled.
     * @param  bool  $linkable  Whether it can be linked to a person by hand now: a person's record that was
     *                          read and matched nobody, not linked since.
     * @param  bool  $gone  Whether it is a record linked here that the source no longer gives.
     * @param  ?ImportLinkEnd  $linkEnd  For a record the source no longer gives, how its link has ended
     *                                   since, if it has; null otherwise.
     */
    public function __construct(
        public string $kind,
        public string $sourceReference,
        public string $reason,
        public ?PublicId $personId = null,
        public bool $settled = false,
        public bool $linkable = false,
        public bool $gone = false,
        public ?ImportLinkEnd $linkEnd = null,
    ) {}
}
