<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\AccountingPosting;
use App\ApiClient\AccountingPostingList;
use App\ApiClient\AccountingRecordType;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;

/**
 * The posting of one record to the books (docs/design.md PAY-15, QBO-6), as a record's page asks for its
 * line: by `listAccountingPostings` for the record's type and id, added to the page's round. It is asked
 * only of a person who may read the postings, and is none where they may not, where the read is refused,
 * and where the record has no posting, so the page draws no line.
 */
final readonly class RecordPostings
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may read the postings.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
    ) {}

    /**
     * Ask for a record's posting, in the page's round; null where the person may not read the postings.
     *
     * @param  AccountingRecordType  $type  The record's type.
     * @param  string  $recordId  The record's id.
     * @return ?PendingCall<AccountingPostingList>
     */
    public function ask(AccountingRecordType $type, string $recordId): ?PendingCall
    {
        return $this->access->mayCall('listAccountingPostings') ? $this->pool->listAccountingPostings(recordType: $type, recordId: $recordId) : null;
    }

    /**
     * The posting asked for; null where none was asked, the read was refused, or there is none.
     *
     * @param  ?PendingCall<AccountingPostingList>  $asked  What {@see ask()} gave.
     */
    public static function getResult(?PendingCall $asked): ?AccountingPosting
    {
        $answer = $asked?->answer();

        return $answer instanceof AccountingPostingList ? ($answer->items[0] ?? null) : null;
    }
}
