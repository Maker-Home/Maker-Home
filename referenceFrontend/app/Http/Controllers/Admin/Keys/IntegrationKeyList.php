<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiPool;
use App\ApiClient\IntegrationKeyList as Keys;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of integration keys as it declares itself (ADM-1, API-22, INT-14), read a page at a time with the
 * query as the list's reader kept it.
 *
 * Its three filters are each a yes or no. It has no search, no orders and no built-in views, since the
 * operation takes no search or order. A key's page steps through it as it was filtered. Its report takes
 * its filters by the same names, so its Views menu holds the person's own saved views and those others
 * share.
 */
final readonly class IntegrationKeyList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.keys.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listIntegrationKeys';

    /** The report of this list, which takes its filters by the same names. */
    public const string REPORT = 'integrationKeyList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a key's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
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
            neighbors: self::class,
            filters: [
                ListFilter::yesOrNo('revoked', 'Revoked')->shownFromStart(),
                ListFilter::yesOrNo('quiet', 'Stopped checking in')->shownFromStart(),
                ListFilter::yesOrNo('outlivesMaker', 'Maker can no longer back it')->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Keys|Refusal
    {
        return $this->pool->listIntegrationKeys(
            quiet: $query->bool('quiet'),
            revoked: $query->bool('revoked'),
            outlivesMaker: $query->bool('outlivesMaker'),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a key's neighbors in the list under the same filters.
     *
     * @param  string  $recordId  The key's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readIntegrationKeyNeighbors(
            $recordId,
            quiet: $query->bool('quiet'),
            revoked: $query->bool('revoked'),
            outlivesMaker: $query->bool('outlivesMaker'),
        );
    }
}
