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
 * Fetch a file of a page for everyone (docs/design.md CNT-1, CNT-3; decision 51 of the plan): the file
 * itself, as an attachment that must not be stored and is never shown as a page. Anyone may fetch it. A
 * file of a page for a set of people is answered not found here, as its page is.
 */
final readonly class ReadPublicPageFile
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
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a file of a page that is not for
     *                                    everyone, or `unavailable` when the file cannot be given now.
     */
    public function __invoke(Page|PageForAudience $pageId, PageFile|PageFileForAudience $pageFileId): StoredFileDownload|Refusal
    {
        if (! $pageId instanceof Page || ! $pageFileId instanceof PageFile || $pageId->retired_at !== null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download($pageId, $pageFileId);
    }
}
