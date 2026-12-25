<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Accounting\AccountingPostingAnswers;
use App\Support\Accounting\AccountingPostingRow;

/**
 * Read one posting of a record of money to the books (PAY-15, QBO-6).
 *
 * It is answered as its row of the posting log is: where it stands, its tries, its last refusal in the
 * books' own words, what the books made of it, and the customer or vendor it posts to.
 */
final readonly class ReadAccountingPosting
{
    /**
     * @param  AccountingPostingAnswers  $answers  The answer.
     */
    public function __construct(private AccountingPostingAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  AccountingPostingRow  $postingId  The posting the path named.
     */
    public function __invoke(AccountingPostingRow $postingId): AccountingPosting
    {
        return $this->answers->one($postingId);
    }
}
