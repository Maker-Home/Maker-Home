<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentList;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of every document as it declares itself (docs/design.md ADM-1, CNT-7, listDocuments): its one
 * filter, Signing, shown from the start, whose address holds `true` for the documents that must be signed
 * and `false` for the rest, as the operation's `signing` takes them. It has no search, no orders, no report,
 * no built-in views and no stepping, since the API has none of them for documents. It asks the API for a
 * page of the list with the query as the list's reader kept it.
 */
final readonly class DocumentsList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.documents.index';

    /** The address's field of whether a document must be signed, as the operation names it. */
    public const string SIGNING = 'signing';

    /** The value of {@see SIGNING} for the documents that must be signed. */
    public const string SIGNED = 'true';

    /** The value of {@see SIGNING} for the documents that need not be signed. */
    public const string NOT_SIGNED = 'false';

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which AdminDocumentsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: 'listDocuments',
            filters: [
                ListFilter::choice(self::SIGNING, 'Signing', [self::SIGNED => 'Must be signed', self::NOT_SIGNED => 'Need not be signed'])->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): DocumentList|Refusal
    {
        $signing = $query->get(self::SIGNING);

        return $this->api->listDocuments(
            signing: $signing === null ? null : $signing === self::SIGNED,
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
