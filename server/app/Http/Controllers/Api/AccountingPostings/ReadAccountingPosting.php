<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Accounting\AccountingPostings;
use App\Support\Accounting\AccountingPostingRow;

/**
 * Read one posting of a record of money to the books (docs/design.md PAY-15, QBO-6).
 */
final readonly class ReadAccountingPosting
{
    /**
     * @param  AccountingPostings  $postings  The postings.
     */
    public function __construct(private AccountingPostings $postings) {}

    /**
     * Read it.
     *
     * @param  AccountingPostingRow  $postingId  The posting the path named.
     */
    public function __invoke(AccountingPostingRow $postingId): AccountingPosting
    {
        return AccountingPosting::of($postingId, $this->postings->peopleOf([$postingId])[$postingId->personKey ?? 0] ?? null);
    }
}
