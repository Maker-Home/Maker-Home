<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Imports\UnplacedEntry;

/**
 * A record an import run could not place, as the API gives it (docs/design.md MIG-3).
 */
final readonly class UnplacedRecord
{
    /**
     * @param  string  $kind  The kind of record at the source.
     * @param  string  $sourceReference  The source's own reference for the record.
     * @param  string  $reason  Why it could not be placed.
     */
    public function __construct(
        public string $kind,
        public string $sourceReference,
        public string $reason,
    ) {}

    /**
     * The answer for a record as stored.
     *
     * @param  UnplacedEntry  $record  The record.
     */
    public static function of(UnplacedEntry $record): self
    {
        return new self($record->kind, $record->sourceReference, $record->reason);
    }
}
