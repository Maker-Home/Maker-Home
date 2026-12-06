<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiPool;
use App\ApiClient\DocumentList;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of every document as it declares itself (docs/design.md ADM-1, CNT-7, listDocuments,
 * readDocumentNeighbors): its one filter, Signing, shown from the start, whose address holds `true` for the
 * documents that must be signed and `false` for the rest, as the operations' `signing` takes them. It has no
 * search, no orders, no report and no built-in views, since the API has none of them for documents. A
 * document's page opened from it steps through it. It asks the API for a page of the list, and for a
 * document's neighbors in it, with the query as the list's reader kept it.
 */
final readonly class DocumentsList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.documents.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listDocuments';

    /** The address's field of whether a document must be signed, as the operation names it. */
    public const string SIGNING = 'signing';

    /** The value of {@see SIGNING} for the documents that must be signed. */
    public const string SIGNED = 'true';

    /** The value of {@see SIGNING} for the documents that need not be signed. */
    public const string NOT_SIGNED = 'false';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a document's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminDocumentsServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            filters: [
                ListFilter::choice(self::SIGNING, 'Signing', [self::SIGNED => 'Must be signed', self::NOT_SIGNED => 'Need not be signed'])->shownFromStart(),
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
    public function page(ListQuery $query): DocumentList|Refusal
    {
        return $this->pool->listDocuments(
            signing: $this->signing($query),
            retired: $query->bool(ListFilter::RETIRED),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a document's neighbors in the list, with the same filter and no page.
     *
     * @param  string  $recordId  The document's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readDocumentNeighbors($recordId, signing: $this->signing($query), retired: $query->bool(ListFilter::RETIRED));
    }

    /**
     * Only the documents that must be signed, or only those that need not, as the query holds it; null for both.
     *
     * @param  ListQuery  $query  The list's query.
     */
    private function signing(ListQuery $query): ?bool
    {
        $signing = $query->get(self::SIGNING);

        return $signing === null ? null : $signing === self::SIGNED;
    }
}
