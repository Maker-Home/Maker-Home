<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ToolList as Tools;
use App\Http\Controllers\Admin\Events\AreaChoices;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of tools as it declares itself (docs/design.md ADM-1, ACC-29, listTools): the area a tool is
 * in, which keeps the tools in it and in every area inside it, and whether it is in service, both shown
 * from the start. It has no search, no orders, no stepping and no built-in views, since the operation
 * takes no search or order and the server has no read of a tool's neighbors. Its report, `toolList`,
 * takes its filters by the same names, so its Views menu holds the person's own saved views and those
 * others share. The contract names no permission on either filter. It asks the API for
 * a page of the list with the query as the list's reader kept it.
 */
final readonly class ToolList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.tools.index';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'toolList';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminPlacesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listTools',
            report: self::REPORT,
            filters: [
                ListFilter::record('areaId', 'Area', AreaChoices::class)->shownFromStart(),
                ListFilter::yesOrNo('inService', 'In service')->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Tools|Refusal
    {
        return $this->api->listTools(
            areaId: $query->get('areaId'),
            inService: $query->bool('inService'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
