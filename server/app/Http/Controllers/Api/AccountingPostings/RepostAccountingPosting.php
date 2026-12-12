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
 * Post again a record whose object was deleted in the books (docs/design.md QBO-5): the plugin first reads
 * the object, and it is posted again only once the books show it gone. It answers the posting as it then stands.
 */
final readonly class RepostAccountingPosting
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
     * Post it again.
     *
     * @param  Request  $request  The request, which carries no body.
     * @param  AccountingPostingRow  $postingId  The posting the path named.
     * @return AccountingPosting|Refusal A refusal with code `alreadyExists` while the books hold the object, `postingStateRefused` for one that waits or failed.
     */
    public function __invoke(Request $request, AccountingPostingRow $postingId): AccountingPosting|Refusal
    {
        $done = $this->export->repost($postingId);
        if ($done instanceof Refusal) {
            return $done;
        }

        return AccountingPosting::of($done, $this->postings->peopleOf([$done])[$done->personKey ?? 0] ?? null);
    }
}
