<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Audit;

use App\ApiClient\ApiClient;
use App\ApiClient\AuditEntryList;
use App\ApiClient\AuditEntryType;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AuditWords;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The audit trail as it declares itself (docs/design.md ADM-1, AUD-7, listAuditEntries): the type of
 * entry and the days it was made in, shown from the start, each day sent as the moment it begins in the
 * organization's time zone, from the first and before the second; and, under Add filter, who did it (a
 * person, an API key or a personal access token), the person an entry is about, the record's type and id, a system setting's key,
 * the action and the request. A link from another page or from an entry sets one of these. It has no
 * search and no orders, since the operation takes neither, and no stepping, since the API has no read of
 * an entry's neighbors and an entry has no page of its own. The contract names no permission on any of
 * its filters. Its report is `auditTrail`, which takes every filter by the same name, a day as its moment.
 * Its built-in views: Sign-ins, Security alerts and Sensitive details viewed. It asks the API for a page
 * of the list with the query as the list's reader kept it.
 */
final readonly class AuditList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.audit';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAuditEntries';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'auditTrail';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which AdminAuditServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            report: self::REPORT,
            filters: [
                ListFilter::choice('type', 'Entry type', AuditWords::entryTypes())->shownFromStart(),
                ListFilter::days('from', 'to', 'When')->asMoments()->withPreset('datePreset')->shownFromStart(),
                ListFilter::text('actorPersonId', 'Done by'),
                ListFilter::text('integrationKeyId', 'Done with the API key'),
                ListFilter::text('personalTokenId', 'Done with the personal access token'),
                ListFilter::text('aboutPersonId', 'About'),
                ListFilter::text('recordType', 'Record type'),
                ListFilter::text('recordId', 'Record id'),
                ListFilter::text('settingKey', 'Setting'),
                ListFilter::text('operationId', 'Action'),
                ListFilter::text('requestId', 'Request id'),
            ],
            views: [
                new BuiltInView('Sign-ins', ['type' => AuditEntryType::SignIn->value]),
                new BuiltInView('Security alerts', ['type' => AuditEntryType::Security->value]),
                new BuiltInView('Sensitive details viewed', ['type' => AuditEntryType::SensitiveRead->value]),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): AuditEntryList|Refusal
    {
        $zone = $this->time->zone();

        return $this->api->listAuditEntries(
            from: $query->moment('from', $zone),
            to: $query->moment('to', $zone),
            datePreset: $query->preset('datePreset')?->value,
            actorPersonId: $query->get('actorPersonId'),
            integrationKeyId: $query->get('integrationKeyId'),
            personalTokenId: $query->get('personalTokenId'),
            recordType: $query->get('recordType'),
            recordId: $query->get('recordId'),
            type: AuditEntryType::tryFrom($query->get('type') ?? ''),
            operationId: $query->get('operationId'),
            requestId: $query->get('requestId'),
            aboutPersonId: $query->get('aboutPersonId'),
            settingKey: $query->get('settingKey'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
