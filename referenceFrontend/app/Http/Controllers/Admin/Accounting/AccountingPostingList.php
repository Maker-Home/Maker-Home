<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Accounting;

use App\ApiClient\AccountingPostingList as Postings;
use App\ApiClient\AccountingPostingState;
use App\ApiClient\AccountingRecordType;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\AccountingWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of postings to the books as it declares itself (docs/design.md ADM-1, PAY-15, QBO-6,
 * listAccountingPostings): its two filters, where a posting stands and the type of record it posts, both
 * shown from the start, the record's id, which a task of the list Accounting postings sets with its type so the list holds
 * that record's one posting, and the built-in views Failed and Waits for a person. It has no search, no
 * orders, no report and no stepping, since the operation takes none of them and a posting has no page of
 * its own. It asks the API for a page of the list, the newest first, with the query as the list's reader
 * kept it.
 */
final readonly class AccountingPostingList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.accountingPostings.index';

    /** The operation that answers the list. */
    public const string OPERATION = AccountingWords::LIST;

    /** The address's field of where a posting stands. */
    public const string STATE = 'state';

    /** The address's field of the type of record. */
    public const string TYPE = 'recordType';

    /** The address's field of one record's id, which a task of the list Accounting postings sets. */
    public const string RECORD = 'recordId';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminAccountingServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::choice(self::STATE, 'Status', AccountingWords::states())->shownFromStart(),
                ListFilter::choice(self::TYPE, 'Type', AccountingWords::recordTypes())->shownFromStart(),
                ListFilter::text(self::RECORD, 'Record')->setElsewhere(),
            ],
            views: [
                new BuiltInView('Failed', [self::STATE => AccountingPostingState::Failed->value]),
                new BuiltInView('Waits for a person', [self::STATE => AccountingPostingState::NeedsPerson->value]),
            ],
        );
    }

    /**
     * Ask for a page of the list, to answer once the page's other reads are asked.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     * @return PendingCall<Postings>
     */
    public function ask(ListQuery $query): PendingCall
    {
        return $this->pool->listAccountingPostings(
            state: AccountingPostingState::tryFrom($query->get(self::STATE) ?? ''),
            recordType: AccountingRecordType::tryFrom($query->get(self::TYPE) ?? ''),
            recordId: $query->get(self::RECORD),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Postings|Refusal
    {
        return $this->ask($query)->answer();
    }
}
