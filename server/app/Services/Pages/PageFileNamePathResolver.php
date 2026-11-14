<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\PathRecordResolver;
use App\Support\Pages\PageFileName;

/**
 * Resolves `pageFileName` in a path (docs/design.md CNT-1): the name a file is put at on a page, which
 * need not name a file yet, since putting one there is how a file is added. A name of the wrong shape is
 * not found.
 */
final readonly class PageFileNamePathResolver implements PathRecordResolver
{
    /**
     * The name a segment holds.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The page, under `pageId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PageFileName
    {
        return PageFileName::isName($value) ? new PageFileName($value) : null;
    }
}
