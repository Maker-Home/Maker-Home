<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Accounting\AccountingRecordType;

/**
 * What a task of the list Accounting postings is about (docs/design.md PAY-15, QUE-2, QUE-3): the record of money its
 * posting posts, by its type and its id, by which the posting log lists that one posting. Computed when the
 * task is read.
 */
final readonly class AccountingPostingDetails
{
    /**
     * @param  AccountingRecordType  $recordType  What the record is.
     * @param  string  $recordId  This system's id of the record: its public id, or for a move of credit a key of its own.
     */
    public function __construct(
        public AccountingRecordType $recordType,
        public string $recordId,
    ) {}
}
