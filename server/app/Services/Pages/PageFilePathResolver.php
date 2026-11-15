<?php

declare(strict_types=1);

namespace App\Services\Pages;

use App\Contracts\PathRecordResolver;
use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Support\Pages\PageFileForAudience;
use App\Support\Pages\PageForAudience;

/**
 * Resolves `pageFileId` in a path (docs/design.md SEC-10, CNT-3): a file of the page the path named before
 * it, by its public id. Files obey the page, so a file of a page shown to a set of people is given as
 * {@see PageFileForAudience}, reached as its page is, and a file of any other page as its plain record. On
 * a page shown to a set, an id that names no file of it, another page's file included, is given the same
 * way holding no file, so a caller outside the set is refused as for the page and learns nothing of which
 * ids are its files; on any other page such an id is not found.
 */
final readonly class PageFilePathResolver implements PathRecordResolver
{
    /**
     * @param  PageFiles  $files  The pages' files.
     */
    public function __construct(private PageFiles $files) {}

    /**
     * The file an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The page, under `pageId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): PageFile|PageFileForAudience|null
    {
        $named = $resolvedBefore['pageId'] ?? null;
        if (! $named instanceof Page && ! $named instanceof PageForAudience) {
            return null;
        }
        $file = $this->files->find(PageForAudience::pageOf($named), $value);
        if ($named instanceof PageForAudience) {
            return new PageFileForAudience($file, $named->audience);
        }

        return $file;
    }
}
