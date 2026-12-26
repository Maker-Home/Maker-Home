<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Audit;

use App\ApiClient\ApiPool;
use App\ApiClient\AuditEntryList;
use App\ApiClient\AuditEntryType;
use App\ApiClient\AuditTransactionList;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AuditWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The audit trail as it declares itself (ADM-1, AUD-1, AUD-7), one row for each transaction, read a page at
 * a time with the query as the list's reader kept it.
 *
 * Every filter of the list is a filter of the operation and of its report, which takes each by the same
 * name, a day sent as the moment it begins in the organization's time zone and Done by as the origins it
 * sends; the report has no default, so a view that holds no origins is Everything. Set to one transaction,
 * the list is that transaction's entries one by one, under the other filters too and paged. It has no
 * search and no orders, since the operation takes neither, and no stepping, since an entry has no page of
 * its own.
 */
final readonly class AuditList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.audit';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAuditTransactions';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'auditTrail';

    /** The field of Done by in the address. */
    public const string DONE_BY = 'doneBy';

    /**
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            report: self::REPORT,
            filters: [
                ListFilter::choice('type', 'Entry type', AuditWords::entryTypes())->shownFromStart(),
                ListFilter::days('from', 'before', 'When')->asMoments()->withPreset('datePreset')->shownFromStart(),
                self::doneBy(),
                ListFilter::text('actorPersonId', 'Done by the person'),
                ListFilter::text('integrationKeyId', 'Done with the API key'),
                ListFilter::text('personalTokenId', 'Done with the personal access token'),
                ListFilter::text('aboutPersonId', 'About'),
                ListFilter::text('recordType', 'Record type'),
                ListFilter::text('recordId', 'Record id'),
                ListFilter::text('settingKey', 'Setting'),
                ListFilter::text('operationId', 'Action'),
                ListFilter::text('requestId', 'Request id'),
                ListFilter::text('transactionId', 'Transaction id'),
            ],
            views: [
                new BuiltInView('Sign-ins', ['type' => AuditEntryType::SignIn->value]),
                new BuiltInView('Security alerts', ['type' => AuditEntryType::Security->value]),
            ],
        );
    }

    /**
     * Done by: everything, which sends no origin and which the list opens on; people and keys, through a
     * request or the command line; or the system, through a job or an import (AUD-4, AUD-7).
     */
    public static function doneBy(): ListFilter
    {
        return ListFilter::choice(self::DONE_BY, 'Done by', ['everything' => 'Everything', 'people' => 'People and keys', 'system' => 'The system'])
            ->sentAs('actorOrigin', ['everything' => null, 'people' => 'request,commandLine', 'system' => 'job,import'])
            ->byDefault('everything')
            ->shownFromStart();
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): AuditTransactionList|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listAuditTransactions(
            from: $query->moment('from', $zone),
            before: $query->moment('before', $zone),
            datePreset: $query->preset('datePreset')?->value,
            actorPersonId: $query->get('actorPersonId'),
            actorOrigin: self::doneBy()->sent($query->get(self::DONE_BY)),
            integrationKeyId: $query->get('integrationKeyId'),
            personalTokenId: $query->get('personalTokenId'),
            recordType: $query->get('recordType'),
            recordId: $query->get('recordId'),
            type: AuditEntryType::tryFrom($query->get('type') ?? ''),
            operationId: $query->get('operationId'),
            requestId: $query->get('requestId'),
            transactionId: $query->get('transactionId'),
            aboutPersonId: $query->get('aboutPersonId'),
            settingKey: $query->get('settingKey'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * A page of the entries of the one transaction the list is filtered to (AUD-7), under every other filter
     * of the list as well.
     *
     * @param  ListQuery  $query  The list's query, its page and its transaction included.
     */
    public function entriesOfTransaction(ListQuery $query): AuditEntryList|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listAuditEntries(
            from: $query->moment('from', $zone),
            before: $query->moment('before', $zone),
            datePreset: $query->preset('datePreset')?->value,
            actorPersonId: $query->get('actorPersonId'),
            actorOrigin: self::doneBy()->sent($query->get(self::DONE_BY)),
            integrationKeyId: $query->get('integrationKeyId'),
            personalTokenId: $query->get('personalTokenId'),
            recordType: $query->get('recordType'),
            recordId: $query->get('recordId'),
            type: AuditEntryType::tryFrom($query->get('type') ?? ''),
            operationId: $query->get('operationId'),
            requestId: $query->get('requestId'),
            transactionId: $query->get('transactionId'),
            aboutPersonId: $query->get('aboutPersonId'),
            settingKey: $query->get('settingKey'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * The one transaction the list is filtered to, read once for its header, which every page of its
     * entries shares.
     */
    public function transaction(string $transactionId): AuditTransactionList|Refusal
    {
        return $this->pool->listAuditTransactions(transactionId: $transactionId, limit: 1)->answer();
    }
}
