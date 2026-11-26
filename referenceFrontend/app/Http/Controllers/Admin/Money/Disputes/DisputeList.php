<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\ApiClient;
use App\ApiClient\PaymentReportsDisputeList;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of disputes as it declares itself (docs/design.md ADM-1, PAY-11, listDisputes): its one filter,
 * whether a dispute is open, yes or no, shown from the start to a person who may call `readAccount`,
 * which asks the permission the contract names for its field, and the built-in view Open. It has no search, no orders, no report and no stepping, since the
 * operation takes none of them. It asks the API for a page of the list with the query as the list's reader
 * kept it.
 */
final readonly class DisputeList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.disputes.index';

    /** The address's field of whether a dispute is open. */
    public const string OPEN = 'open';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminDisputesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listDisputes',
            filters: [
                ListFilter::yesOrNo(self::OPEN, 'Open', 'readAccount')->shownFromStart(),
            ],
            views: [
                new BuiltInView('Open', [self::OPEN => 'yes']),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): PaymentReportsDisputeList|Refusal
    {
        return $this->api->listDisputes(
            open: $query->bool(self::OPEN),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
