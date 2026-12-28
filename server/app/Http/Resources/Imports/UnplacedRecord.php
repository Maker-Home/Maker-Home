<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Imports\UnplacedEntry;
use App\Support\PublicId;

/**
 * A record an import run could not place, or a difference it listed beside one placed, as the API gives
 * it (MIG-3).
 */
#[Example(['type' => 'person', 'sourceReference' => 'SRC-55102', 'reason' => 'No person here has this email address.', 'personId' => null, 'settled' => false, 'linkable' => false])]
final readonly class UnplacedRecord
{
    /**
     * @param  string  $type  The type of record at the source.
     * @param  string  $sourceReference  The source's own reference for the record.
     * @param  string  $reason  Why it could not be placed, or what differs.
     * @param  ?PublicId  $personId  The person here the line is about, such as a person gone from the source or one made who looks like someone on record. Null for none.
     * @param  bool  $settled  Whether an admin has since linked it: a person's record not placed linked to a person by hand. Derived.
     * @param  bool  $linkable  Whether linkImportedRecord takes it now: a person's record the run read and could match to nobody, not linked since. Only a line of the newest finished run of the whole source is linked. Derived.
     */
    public function __construct(
        public string $type,
        public string $sourceReference,
        public string $reason,
        public ?PublicId $personId,
        #[Derived] public bool $settled,
        #[Derived] public bool $linkable,
    ) {}

    /**
     * The answer for a record as stored.
     */
    public static function of(UnplacedEntry $record): self
    {
        return new self($record->type, $record->sourceReference, $record->reason, $record->personId, $record->settled, $record->linkable);
    }
}
