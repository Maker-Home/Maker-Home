<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\ProfileFieldList as ProfileFields;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of profile fields as it declares itself (docs/design.md ADM-1, MEM-13, listProfileFields,
 * readProfileFieldNeighbors): no filter, no search and no order of its own, by key, its page alone in its
 * address. It draws no bar. A field's page opened from it steps through it, its neighbors read from the server
 * with nothing but the field's key, under the list's own sight.
 */
final readonly class ProfileFieldList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.profileFields.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listProfileFields';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a field's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminProfileFieldsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): ProfileFields|Refusal
    {
        return $this->api->listProfileFields($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a field's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The field's key.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readProfileFieldNeighbors($recordId);
    }
}
