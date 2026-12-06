<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationList as Certifications;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of certifications as it declares itself (docs/design.md ADM-1, CERT-1, listCertifications): the
 * search by name; whether a certification is required to enter and whether it carries permissions, shown
 * from the start, each yes or no. It has no orders,
 * since the operation takes no `sort`, and no built-in views. A certification's page opened from it steps
 * through it, its neighbors read with the same search and filters (readCertificationNeighbors); the server
 * gives each caller the certifications the list gives them, a role limited to an area among them. Its report, `certificationList`,
 * takes its search and its filters by the same names, so its Views menu holds the person's own saved views
 * and those others share. The contract names no permission on any filter. It asks the
 * API for a page of the list, and for a certification's neighbors in it, with the query as the list's reader
 * kept it.
 */
final readonly class CertificationList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.certifications.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listCertifications';

    /** The report of this list, which takes its search and its filters by the same names. */
    public const string REPORT = 'certificationList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a certification's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminCertificationsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::yesOrNo('requiredToEnter', 'Required to enter')->shownFromStart(),
                ListFilter::yesOrNo('carriesPermissions', 'Carries permissions')->shownFromStart(),
                ListFilter::retired(),
            ],
            views: [BuiltInView::retired()],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Certifications|Refusal
    {
        return $this->pool->listCertifications(
            search: $query->get('search'),
            requiredToEnter: $query->bool('requiredToEnter'),
            carriesPermissions: $query->bool('carriesPermissions'),
            retired: $query->bool(ListFilter::RETIRED),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a certification's neighbors in the list, with the same search and filters and no page.
     *
     * @param  string  $recordId  The certification's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readCertificationNeighbors(
            $recordId,
            search: $query->get('search'),
            requiredToEnter: $query->bool('requiredToEnter'),
            carriesPermissions: $query->bool('carriesPermissions'),
            retired: $query->bool(ListFilter::RETIRED),
        );
    }
}
