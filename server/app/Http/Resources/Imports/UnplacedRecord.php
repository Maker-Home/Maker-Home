<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Imports\UnplacedEntry;
use App\Support\PublicId;

/**
 * A record an import run could not place, or a difference it listed beside one placed, as the API gives
 * it (docs/design.md MIG-3).
 */
final readonly class UnplacedRecord
{
    /**
     * @param  string  $kind  The kind of record at the source.
     * @param  string  $sourceReference  The source's own reference for the record.
     * @param  string  $reason  Why it could not be placed, or what differs.
     * @param  ?PublicId  $personId  The person here the line is about, such as a person the source no longer gives or one made who looks like someone on record. Null for none.
     * @param  bool  $settled  Whether it is a person's record not placed that an admin has since linked to a person by hand.
     */
    public function __construct(
        public string $kind,
        public string $sourceReference,
        public string $reason,
        public ?PublicId $personId,
        public bool $settled,
    ) {}

    /**
     * The answer for a record as stored.
     *
     * @param  UnplacedEntry  $record  The record.
     */
    public static function of(UnplacedEntry $record): self
    {
        return new self($record->kind, $record->sourceReference, $record->reason, $record->personId, $record->settled);
    }
}
