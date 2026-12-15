<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\ViolationList as Violations;
use App\ApiClient\ViolationStatus;
use App\Http\Controllers\Admin\Sessions\AreaChoices;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;
use App\Support\Admin\ViolationWords;

/**
 * The list of violations as it declares itself (docs/design.md ADM-1, VIO-10, listViolations): its filters,
 * the type and the status shown from the start, then the period it happened in, the person, whether the person
 * is at a threshold, the area and the tool; and the built-in views Counting, At a threshold and Withdrawn. It
 * has no search and no orders, since the API has neither for violations: the newest that happened come first.
 * A violation's page steps through it (readViolationNeighbors). It asks the API for a page of the list, and
 * for a violation's neighbors in it, with the query as the list's reader kept it.
 */
final readonly class ViolationList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.violations.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listViolations';

    /** The address's field of the type. */
    public const string TYPE = 'violationTypeId';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** The address's field of whether the person is at a threshold. */
    public const string AT_THRESHOLD = 'atThreshold';

    /** The address's fields of the period. */
    public const string FROM = 'occurredFrom';

    public const string BEFORE = 'occurredBefore';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the period is in.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The list's declaration, which ViolationsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::record(self::TYPE, 'Type', ViolationTypeChoices::class, 'listViolationTypes')->shownFromStart(),
                ListFilter::choice(self::STATUS, 'Status', ViolationWords::statuses())->shownFromStart(),
                ListFilter::days(self::FROM, self::BEFORE, 'Happened')->asMoments(),
                ListFilter::person('personId', 'Person'),
                ListFilter::yesOrNo(self::AT_THRESHOLD, 'At a threshold'),
                ListFilter::record('areaId', 'Area', AreaChoices::class, 'listAreas'),
                ListFilter::record('toolId', 'Tool', ToolChoices::class, 'listTools'),
            ],
            views: [
                new BuiltInView('Counting', [self::STATUS => ViolationStatus::Counting->value]),
                new BuiltInView('At a threshold', [self::AT_THRESHOLD => 'yes']),
                new BuiltInView('Withdrawn', [self::STATUS => ViolationStatus::Withdrawn->value]),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Violations|Refusal
    {
        return $this->pool->listViolations(...$this->filters($query), cursor: $query->get(ListDeclaration::CURSOR), returnTotalSize: true)->answer();
    }

    /**
     * Ask for a violation's neighbors in the list, with the filters the list's address holds.
     *
     * @param  string  $recordId  The violation's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readViolationNeighbors($recordId, ...$this->filters($query));
    }

    /**
     * The list's filters as the address holds them, by the names of the API's fields: the one place a page of
     * the list and a violation's neighbors in it both take them from, so the two cannot part.
     *
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return array{personId: ?string, violationTypeId: ?string, status: ?string, atThreshold: ?bool, occurredFrom: ?\DateTimeImmutable, occurredBefore: ?\DateTimeImmutable, areaId: ?string, toolId: ?string}
     */
    private function filters(ListQuery $query): array
    {
        // The organization's zone is read only where the address names a day.
        $zone = $query->get(self::FROM) === null && $query->get(self::BEFORE) === null ? new \DateTimeZone('UTC') : $this->time->zone();

        return [
            'personId' => $query->get('personId'),
            'violationTypeId' => $query->get(self::TYPE),
            'status' => $query->get(self::STATUS),
            'atThreshold' => $query->bool(self::AT_THRESHOLD),
            'occurredFrom' => $query->moment(self::FROM, $zone),
            'occurredBefore' => $query->moment(self::BEFORE, $zone),
            'areaId' => $query->get('areaId'),
            'toolId' => $query->get('toolId'),
        ];
    }
}
