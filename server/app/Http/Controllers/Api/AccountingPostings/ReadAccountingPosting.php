<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Accounting\AccountingPostingAnswers;
use App\Support\Accounting\AccountingPostingRow;

/**
 * Read one posting of a record of money to the books (docs/design.md PAY-15, QBO-6).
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
