<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Agreements\Agreement;
use App\Http\Resources\Agreements\AgreementList;
use App\Services\Agreements\AgreementBook;
use App\Support\Refusal;

/**
 * List the agreements (docs/design.md AGR-1, AGR-5): each with its current version, by their keys. Anyone
 * may read them, since a person reads what they will sign before joining.
 */
final readonly class ListAgreements
{
    /**
     * @param  AgreementBook  $book  The agreements.
     */
    public function __construct(private AgreementBook $book) {}

    /**
     * One page of the agreements.
     *
     * @param  PagedListRequest  $request  The page.
     * @return AgreementList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): AgreementList|Refusal
    {
        $page = $this->book->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $current = $this->book->currentVersions($page->items);
        $items = [];
        foreach ($page->items as $agreement) {
            $items[] = Agreement::of($agreement, $current[$agreement->id]);
        }

        return new AgreementList($items, $page->nextCursor);
    }
}
