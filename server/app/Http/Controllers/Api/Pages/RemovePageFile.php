<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Services\Pages\PageFiles;
use App\Support\Pages\PageFileForAudience;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * Remove a file from a page (docs/design.md CNT-1, CNT-3): it can be fetched no more, and its stored file
 * is removed. A body that named it then names nothing, which a client shows as a missing file.
 */
final readonly class RemovePageFile
{
    /**
     * @param  PageFiles  $files  The pages' files.
     */
    public function __construct(private PageFiles $files) {}

    /**
     * Remove it.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @param  PageFile|PageFileForAudience  $pageFileId  The file of it the path names.
     * @return ?Refusal A refusal with code `pageRetired` for a retired page.
     */
    public function __invoke(Page|PageForAudience $pageId, PageFile|PageFileForAudience $pageFileId): ?Refusal
    {
        $removed = $this->files->remove(PageForAudience::pageOf($pageId), PageFileForAudience::fileOf($pageFileId));

        return $removed instanceof Refusal ? $removed : null;
    }
}
