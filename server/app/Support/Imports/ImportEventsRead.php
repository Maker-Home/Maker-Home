<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;

/**
 * What a whole run read of a source's events (docs/design.md MIG-2, MIG-3, MIG-6): every event as the
 * source's list shows it, which is whole, those read in full, and how many of those that needed a read in
 * full this run did not make, which wait for the runs that follow. From a source that gives no outline,
 * the list is the events read in full, every one.
 */
final readonly class ImportEventsRead
{
    /**
     * @param  list<ImportedRecord>  $listed  Every event as the source's list shows it: outlines, or the records in full.
     * @param  array<string, ImportedRecord>  $full  The events read in full, by the source's id.
     * @param  array<string, true>  $waiting  The events that need a read in full this run did not make, by the source's id.
     * @param  bool  $fromOutlines  Whether the list is of outlines.
     * @param  \DateTimeImmutable  $began  When the run began to read, after which an event that had ended is kept as read.
     */
    public function __construct(
        public array $listed,
        public array $full,
        public array $waiting,
        public bool $fromOutlines,
        public \DateTimeImmutable $began,
    ) {}
}
