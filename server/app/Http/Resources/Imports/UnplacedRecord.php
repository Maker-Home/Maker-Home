<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Enums\Imports\ImportLinkEnd;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Imports\UnplacedEntry;
use App\Support\PublicId;

/**
 * A record an import run could not place, or a difference it listed beside one placed, as the API gives
 * it (MIG-3).
 */
#[Example(['type' => 'person', 'sourceReference' => 'SRC-55102', 'reason' => 'No person here has this email address.', 'personId' => null, 'settled' => false, 'linkable' => false, 'gone' => false, 'linkEnd' => null])]
final readonly class UnplacedRecord
{
    /**
     * @param  string  $type  The type of record at the source.
     * @param  string  $sourceReference  The source's own reference for the record.
     * @param  string  $reason  Why it could not be placed, or what differs.
     * @param  ?PublicId  $personId  The person here the line is about, such as a person gone from the source or one made who looks like someone on record. Null for none.
     * @param  bool  $settled  Whether an admin has since settled it: a person's record not placed linked to a person by hand, or a record gone from the source settled with settleGoneImportRecord, and by no other end of its link. Derived.
     * @param  bool  $linkable  Whether linkImportedRecord takes it now: a person's record the run read and could match to nobody, not linked since. Only a line of the newest finished run of the whole source is linked. Derived.
     * @param  bool  $gone  Whether it is a record linked here that is gone from the source, which settleGoneImportRecord settles. Only a line of the newest finished run of the whole source is settled. Derived.
     * @param  ?ImportLinkEnd  $linkEnd  For a record gone from the source, how its link has ended since the run, if it has: settled is the one end that makes the line settled. Null for none, and on every other line. Derived.
     */
    public function __construct(
        public string $type,
        public string $sourceReference,
        public string $reason,
        public ?PublicId $personId,
        #[Derived] public bool $settled,
        #[Derived] public bool $linkable,
        #[Derived] public bool $gone,
        #[Derived] public ?ImportLinkEnd $linkEnd,
    ) {}

    /**
     * The answer for a record as stored.
     */
    public static function of(UnplacedEntry $record): self
    {
        return new self($record->type, $record->sourceReference, $record->reason, $record->personId, $record->settled, $record->linkable, $record->gone, $record->linkEnd);
    }
}
