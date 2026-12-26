<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Accounting\AccountingRecordType;
use App\Support\Contract\Example;
use App\Support\Tasks\AccountingPostingDetails;

/**
 * What a posting to mend posts, as the API gives it on a task of the list Accounting postings (PAY-15,
 * QUE-3): the record's type and id, the two that listAccountingPostings takes as `recordType` and `recordId`,
 * so the posting log is listed on that one posting.
 */
#[Example(['recordType' => 'payment', 'recordId' => 'Fy7nG3wR'])]
final readonly class TaskAccountingPosting
{
    /**
     * @param  AccountingRecordType  $recordType  What the record is.
     * @param  string  $recordId  This system's id of the record: its public id, or for a move of credit a key of its own.
     */
    public function __construct(
        public AccountingRecordType $recordType,
        public string $recordId,
    ) {}

    /**
     * The answer for what a posting posts.
     *
     * @param  AccountingPostingDetails  $facts  What the task list found.
     */
    public static function of(AccountingPostingDetails $facts): self
    {
        return new self($facts->recordType, $facts->recordId);
    }
}
