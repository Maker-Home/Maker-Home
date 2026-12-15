<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Requests\AccountingPostings\ListAccountingPostingsRequest;
use App\Http\Resources\AccountingPostings\AccountingPosting;
use App\Services\Accounting\AccountingPostings;
use App\Services\People\PersonRecordService;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the postings of records of money to the books (docs/design.md PAY-15, QBO-6, W-150): the posting log,
 * reached from the accounting plugin's page and from a task of the list Accounting postings, and a record's page
 * for its own posting, by its id. The newest first.
 * A record that waits and was never tried has no posting yet: the job makes one within minutes.
 */
final readonly class ListAccountingPostings
{
    /**
     * @param  AccountingPostings  $postings  The postings.
     * @param  PersonRecordService  $people  Finds the person a filter names.
     */
    public function __construct(
        private AccountingPostings $postings,
        private PersonRecordService $people,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListAccountingPostingsRequest  $request  The filters and the page.
     * @return Page<AccountingPosting>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListAccountingPostingsRequest $request): Page|Refusal
    {
        $personKey = null;
        if ($request->personId() !== null) {
            $person = $this->people->find($request->personId());
            $personKey = $person === null ? 0 : $person->id;
        }
        $page = $this->postings->page($request->page(), $request->state(), $request->recordType(), $request->recordId(), $personKey);
        if ($page instanceof Refusal) {
            return $page;
        }
        $people = $this->postings->peopleOf($page->items);

        return $page->withItems(array_map(static fn (AccountingPostingRow $row): AccountingPosting => AccountingPosting::of($row, $row->personKey === null ? null : ($people[$row->personKey] ?? null)), $page->items));
    }
}
