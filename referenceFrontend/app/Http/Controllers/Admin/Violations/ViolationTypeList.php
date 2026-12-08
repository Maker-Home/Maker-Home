<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ViolationTypeList as Types;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of violation types as it declares itself (docs/design.md ADM-1, VIO-1, listViolationTypes): the one
 * filter of the retired, shown from the start, with its built-in view Deleted, and no search, no order and no
 * stepping, since the API gives no neighbors of a type. It asks the API for a page of the list with the query
 * as the list's reader kept it.
 */
final readonly class ViolationTypeList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.violationTypes.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listViolationTypes';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which ViolationsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [ListFilter::retired()],
            views: [BuiltInView::retired()],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Types|Refusal
    {
        return $this->pool->listViolationTypes(
            retired: $query->bool(ListFilter::RETIRED),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
