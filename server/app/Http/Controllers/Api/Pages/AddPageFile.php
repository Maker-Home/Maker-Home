<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Pages\AddPageFileRequest;
use App\Http\Resources\Pages\PageFile;
use App\Models\Pages\Page;
use App\Services\Pages\PageFiles;
use App\Support\Files\FileRefused;
use App\Support\Pages\PageFileName;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * Put a file on a page at a name (docs/design.md CNT-1, CNT-3; decision 51 of the plan): a picture, a
 * document or plain text, its bytes the body of the call. Its type is decided from its bytes and it is
 * held to the size a page's file may have. A file put at a name the page has already replaces that file
 * and keeps its id, so the page's body still names it. It is kept for the page, outside the web root, and
 * reached only through the page.
 */
final readonly class AddPageFile
{
    /**
     * @param  PageFiles  $files  The pages' files.
     */
    public function __construct(private PageFiles $files) {}

    /**
     * Put it.
     *
     * @param  AddPageFileRequest  $request  The file.
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @param  PageFileName  $pageFileName  The name the path puts it at.
     * @return PageFile|Refusal A refusal with code `fileRefused` for a file of a type a page does not take,
     *                          too large or empty; `requestTooLarge` for a body past what one request may
     *                          carry; `pageRetired` for a retired page; `unavailable` when no storage plugin
     *                          can take it now, or when fewer bytes arrived than the call stated.
     */
    public function __invoke(AddPageFileRequest $request, Page|PageForAudience $pageId, PageFileName $pageFileName): PageFile|Refusal
    {
        $sent = $request->sentFile($this->files->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $put = $this->files->put(PageForAudience::pageOf($pageId), $pageFileName, $sent);
        if ($put instanceof FileRefused) {
            return new Refusal(RefusalCode::FileRefused, 'A page does not take that file: it takes pictures, PDF documents and plain text, up to 20 MB.', "The file was refused: {$put->reason->value}.", ['file' => 'This file is not taken.']);
        }

        return $put instanceof Refusal ? $put : PageFile::of(...$put);
    }
}
