<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\PermissionKey;
use App\ApiClient\ProgramList;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The Demand tab of the Demand page as its list declares itself (docs/design.md ADM-1, EVT-20, listPrograms):
 * whether a program needs a teacher and whether it has unmet demand, each yes or no, then Show, the
 * classes with demand, which the list opens on, or every class; each shown from the start, with the
 * permission the contract names for its field. A needs-attention list's links set one of them. It has no
 * search, no orders, no built-in views, no report and no stepping. It asks the API for a page of the
 * programs of type class alone with the query as the list's reader kept it.
 */
final readonly class DemandList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.demand.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPrograms';

    /** The address's field of Show: the classes with demand, or every class. */
    public const string SHOW = 'show';

    /** The choice of Show that holds every class. */
    public const string ALL = 'all';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which DemandAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::yesOrNo('needsTeacher', DemandWords::NEEDS_TEACHER, PermissionKey::EventsDemandView)->shownFromStart(),
                ListFilter::yesOrNo('unmetDemand', DemandWords::UNMET_DEMAND, PermissionKey::EventsDemandView)->shownFromStart(),
                self::show(),
            ],
        );
    }

    /**
     * Show: the classes with any demand, which the list opens on and which sends `hasDemand`, or every
     * class, which sends nothing (EVT-20).
     */
    public static function show(): ListFilter
    {
        return ListFilter::choice(self::SHOW, 'Show', ['withDemand' => 'Classes with demand', self::ALL => 'All classes'], PermissionKey::EventsDemandView)
            ->sentAs('hasDemand', ['withDemand' => 'true', self::ALL => null])
            ->byDefault('withDemand')
            ->shownFromStart();
    }

    /**
     * A page of the classes.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): ProgramList|Refusal
    {
        return $this->pool->listPrograms(
            needsTeacher: $query->bool('needsTeacher'),
            unmetDemand: $query->bool('unmetDemand'),
            hasDemand: self::show()->sent($query->get(self::SHOW)) === null ? null : true,
            type: ProgramType::ClassValue,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
