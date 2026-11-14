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
 * {@see PageFileForAudience}, reached as its page is, and a file of any other page as its plain record. An
 * id that names no file of that page, another page's file included, is not found.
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
        if ($file === null) {
            return null;
        }

        return $named instanceof PageForAudience ? new PageFileForAudience($file, $named->audience) : $file;
    }
}
