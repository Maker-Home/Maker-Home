<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportKind;
use App\Services\Imports\ImportedDocuments;

/**
 * What a whole run read of a source that gives outlines (docs/design.md MIG-2, MIG-3): every invoice and
 * payment as the source's lists show it, which are whole, and which of them wait for a full read that this
 * run did not make, because their payer is not placed or was left for a later run. The comparison's
 * figures of the source come from the outlines; a document that waits is counted as still to bring, or
 * listed where its payer is not placed, and is never counted as anything else.
 */
final readonly class ImportOutlines
{
    /**
     * @param  list<ImportedRecord>  $invoices  Every invoice as the source's list shows it, voided ones included.
     * @param  list<ImportedRecord>  $payments  Every payment as the source's list shows it.
     * @param  array<string, true>  $waiting  The documents new here or changed at the source that this run
     *                                        did not read in full, by {@see ImportedDocuments::key()}.
     */
    public function __construct(
        public array $invoices,
        public array $payments,
        public array $waiting,
    ) {}

    /**
     * Whether a document waits for a full read this run did not make.
     *
     * @param  ImportKind  $kind  Invoices or payments.
     * @param  string  $outsideId  The source's id for it.
     */
    public function waits(ImportKind $kind, string $outsideId): bool
    {
        return isset($this->waiting[ImportedDocuments::key($kind, $outsideId)]);
    }
}
