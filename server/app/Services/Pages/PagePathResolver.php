<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\PathRecordResolver;
use App\Models\Pages\Page;
use App\Support\Pages\PageForAudience;

/**
 * Resolves `pageId` in a path (docs/design.md SEC-10, CNT-2): a page by its public id, retired or not. A
 * page shown to a set of people is given as {@see PageForAudience}, which the permission function reaches
 * through `audience`; a page for everyone, and a retired one, as its plain record, which only a caller who
 * holds the permission for every page reaches. So a reader is refused a page for a set they are not in
 * with that set named, and is answered not found for a page for everyone at this address, where the public
 * one serves it, and for a retired page. Whether the caller may reach it is the permission function's,
 * asked next.
 */
final readonly class PagePathResolver implements PathRecordResolver
{
    /**
     * @param  PageBook  $book  The pages.
     */
    public function __construct(private PageBook $book) {}

    /**
     * The page an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Page|PageForAudience|null
    {
        $page = $this->book->find($value);

        return $page === null ? null : $this->book->inPath($page);
    }
}
