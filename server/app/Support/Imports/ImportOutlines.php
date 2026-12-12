<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportType;
use App\Services\Imports\ImportedDocuments;

/**
 * What a run read of a source that gives outlines (docs/design.md MIG-2, MIG-3, MIG-6): every invoice and
 * payment as the source's lists show it, and which of them wait for a full read that this run did not
 * make, because their payer is not placed or was left for a later run. A full run's outlines are whole,
 * and the comparison's figures of the source come from them; a document that waits is counted as still to
 * bring, or listed where its payer is not placed, and is never counted as anything else. An incremental
 * run's are not whole: they are the documents made since its moment, no figure of the source is taken from
 * them, and only the payers whose documents it read whole are known to have every document here.
 */
final readonly class ImportOutlines
{
    /**
     * @param  list<ImportedRecord>  $invoices  Every invoice as the source's list shows it, voided ones included.
     * @param  list<ImportedRecord>  $payments  Every payment as the source's list shows it.
     * @param  array<string, true>  $waiting  The documents new here or changed at the source that this run
     *                                        did not read in full, by {@see ImportedDocuments::key()}.
     * @param  bool  $whole  Whether the outlines are the whole source's, as a full run reads them; false for an incremental run.
     * @param  array<string, true>  $readPayers  For outlines that are not whole, the source's ids of the payers whose
     *                                           documents the run read whole; unused for whole outlines.
     */
    public function __construct(
        public array $invoices,
        public array $payments,
        public array $waiting,
        public bool $whole = true,
        public array $readPayers = [],
    ) {}

    /**
     * Whether a payer may have a document that is not here: one whose invoice waits for a full read, or,
     * for outlines that are not whole, any payer whose documents the run did not read whole.
     *
     * @param  string  $payer  The source's id for the payer.
     * @param  array<string, true>  $waitingPayers  The payers with an invoice among the outlines that waits.
     */
    public function payerWaits(string $payer, array $waitingPayers): bool
    {
        return isset($waitingPayers[$payer]) || (! $this->whole && ! isset($this->readPayers[$payer]));
    }

    /**
     * Whether a document waits for a full read this run did not make.
     *
     * @param  ImportType  $type  Invoices or payments.
     * @param  string  $externalId  The source's id for it.
     */
    public function waits(ImportType $type, string $externalId): bool
    {
        return isset($this->waiting[ImportedDocuments::key($type, $externalId)]);
    }
}
