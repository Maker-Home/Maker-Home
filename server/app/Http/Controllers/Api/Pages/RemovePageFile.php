<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Services\Pages\PageAuthors;
use App\Services\Pages\PageFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Pages\PageFileForAudience;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a file from a page (docs/design.md CNT-1, CNT-3): it can be fetched no more, and its stored file
 * is removed. A body that named it then names nothing, which a client shows as a missing file. Removing a
 * file is a change to the page, so the page stands at its next version, with who removed it; the versions
 * that held the file still list it, and say that its bytes are not kept.
 */
final readonly class RemovePageFile
{
    /**
     * @param  PageFiles  $files  The pages' files.
     * @param  PageAuthors  $authors  Who is removing it.
     */
    public function __construct(
        private PageFiles $files,
        private PageAuthors $authors,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @param  PageFile|PageFileForAudience  $pageFileId  The file of it the path names.
     * @return ?Refusal A refusal with code `notFound` for an id that names no file of the page, or
     *                  `pageRetired` for a retired page.
     */
    public function __invoke(Request $request, Page|PageForAudience $pageId, PageFile|PageFileForAudience $pageFileId): ?Refusal
    {
        $file = PageFileForAudience::fileOf($pageFileId);
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $removed = $this->files->remove(PageForAudience::pageOf($pageId), $file, $this->authors->of($request));

        return $removed instanceof Refusal ? $removed : null;
    }
}
