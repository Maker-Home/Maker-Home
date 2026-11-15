<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Services\Pages\PageFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Pages\PageFileForAudience;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * Fetch a file of any page, for the admins who look after pages (docs/design.md CNT-3): the file itself,
 * as an attachment that must not be stored and is never shown as a page, whoever its page is for. Only
 * the bytes the page holds as it stands are given; a retired page holds none.
 */
final readonly class ReadManagedPageFile
{
    /**
     * @param  PageFiles  $files  Gives the file.
     */
    public function __construct(private PageFiles $files) {}

    /**
     * The file.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @param  PageFile|PageFileForAudience  $pageFileId  The file of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for an id that names no file of the
     *                                    page or a file of a retired page, or `unavailable` when the file
     *                                    cannot be given now.
     */
    public function __invoke(Page|PageForAudience $pageId, PageFile|PageFileForAudience $pageFileId): StoredFileDownload|Refusal
    {
        $page = PageForAudience::pageOf($pageId);
        $file = PageFileForAudience::fileOf($pageFileId);
        if ($page->retired_at !== null || $file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download($page, $file);
    }
}
