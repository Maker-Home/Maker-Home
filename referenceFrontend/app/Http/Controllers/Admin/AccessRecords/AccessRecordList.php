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
 * The access record as it declares itself (docs/design.md ADM-1, ACC-13, SEC-8, listAccessRecords): the
 * days a check was made in, whether it allowed and why it refused, shown from the start, each day sent as
 * the moment it begins in the organization's time zone, from the first and before the second, and whether
 * it was a start or only an ask (ACC-14), shown from the start; and, under
 * Add filter, the person, the tool, the area and the hardware, each by its id, as a row's link sets them,
 * and whether the check let in a member the agreements were not asked of (MIG-24).
 * The contract shows the tool, the area and the hardware only with the permission to see them, so each is
 * left out of the bar without it. It has no search, no orders and no stepping, since the operation takes
 * no search or order and the server has no read of a check's neighbors, and it has no built-in views. Its
 * report, `accessRecordList`, takes its filters by the same names, so its Views menu holds the person's own
 * saved views and those others share. It asks the API for a page of the list with the
 * query as the list's reader kept it.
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
     * @param  ApiPool  $pool  The request's reads sent together.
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
