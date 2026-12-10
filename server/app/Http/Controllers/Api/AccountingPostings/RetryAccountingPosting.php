<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingPostings;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retry a posting to the books now (docs/design.md PAY-15, QBO-5, W-150): one that failed, or one that waits
 * for a person once they mapped again, picked the vendor or connected again. It answers the posting as it
 * then stands, posted or refused again in the books' words. A retry is safe to repeat: the plugin finds an
 * earlier try's object by the record's reference before it makes one.
 */
final readonly class RetryAccountingPosting
{
    /**
     * @param  AccountingExport  $export  Posts.
     * @param  AccountingPostings  $postings  The people of the answer.
     */
    public function __construct(
        private AccountingExport $export,
        private AccountingPostings $postings,
    ) {}

    /**
     * Retry it.
     *
     * @param  Request  $request  The request, which carries no body.
     * @param  AccountingPostingRow  $postingId  The posting the path named.
     * @return AccountingPosting|Refusal A refusal with code `postingStateRefused` for one posted or deleted in the books, `unavailable` where its plugin is off.
     */
    public function __invoke(Request $request, AccountingPostingRow $postingId): AccountingPosting|Refusal
    {
        $done = $this->export->retry($postingId);
        if ($done instanceof Refusal) {
            return $done;
        }

        return AccountingPosting::of($done, $this->postings->peopleOf([$done])[$done->personKey ?? 0] ?? null);
    }
}
