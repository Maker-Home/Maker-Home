<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\AccessRecords;

use App\ApiClient\AccessAction;
use App\ApiClient\AccessRecordList as Records;
use App\ApiClient\ApiPool;
use App\ApiClient\ListAccessRecordsReason;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\AccessRecordWords;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The access record's list as it declares itself: its filters, its report and how it is read (ACC-13, ACC-14,
 * SEC-8, ADM-1).
 *
 * The bar offers the days a check was made in, whether it allowed and why it refused, and whether it was a
 * start or an ask, from the start, and under Add filter the person, the tool, the area and the hardware, each
 * by its id, and whether the check let in a member the agreements were not asked of (MIG-24); the tool, the
 * area and the hardware only with the permission to see them. It has no search, no orders and no stepping,
 * since the operation takes no search or order and the server reads no check's neighbors, and no built-in
 * views; its report takes its filters by the same names, so the Views menu holds the person's saved views and
 * those others share. Each day is sent as the moment it begins in the organization's time zone.
 */
final readonly class AccessRecordList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.accessRecords';

    /** The operation that answers the list. */
    public const string OPERATION = 'listAccessRecords';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'accessRecordList';

    /**
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which AdminAccessRecordsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        $reasons = [];
        foreach (ListAccessRecordsReason::cases() as $reason) {
            $reasons[$reason->value] = AccessRecordWords::reason($reason);
        }
        $actions = [];
        foreach (AccessAction::cases() as $action) {
            $actions[$action->value] = AccessRecordWords::action($action);
        }

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            report: self::REPORT,
            filters: [
                ListFilter::days('checkedAtFrom', 'checkedAtBefore', 'When')->asMoments()->withPreset('checkedAtPreset')->shownFromStart(),
                ListFilter::yesOrNo('allowed', 'Allowed')->shownFromStart(),
                ListFilter::choice('reason', 'Reason', $reasons)->shownFromStart(),
                ListFilter::choice('action', 'Action', $actions)->shownFromStart(),
                ListFilter::text('personId', 'Person'),
                ListFilter::text('toolId', 'Tool', 'listTools'),
                ListFilter::text('areaId', 'Area', 'listAreas'),
                ListFilter::text('hardwareId', 'Hardware', 'listHardware'),
                ListFilter::yesOrNo('agreementsNotAsked', 'Agreements not asked'),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Records|Refusal
    {
        $zone = $this->time->zone();

        return $this->pool->listAccessRecords(
            personId: $query->get('personId'),
            toolId: $query->get('toolId'),
            areaId: $query->get('areaId'),
            hardwareId: $query->get('hardwareId'),
            action: AccessAction::tryFrom($query->get('action') ?? ''),
            allowed: $query->bool('allowed'),
            reason: ListAccessRecordsReason::tryFrom($query->get('reason') ?? ''),
            agreementsNotAsked: $query->bool('agreementsNotAsked'),
            checkedAtFrom: $query->moment('checkedAtFrom', $zone),
            checkedAtBefore: $query->moment('checkedAtBefore', $zone),
            checkedAtPreset: $query->preset('checkedAtPreset')?->value,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
