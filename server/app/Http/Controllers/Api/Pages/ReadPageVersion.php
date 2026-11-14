<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Resources\Pages\PageVersion;
use App\Models\Pages\Page;
use App\Models\Pages\PageVersion as PageVersionRecord;
use App\Services\Pages\PageAnswers;
use App\Support\Pages\PageForAudience;

/**
 * Read one version of a page (docs/design.md CNT-4): the whole page as that change left it, and who made
 * it.
 */
final readonly class ReadPageVersion
{
    /**
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(private PageAnswers $answers) {}

    /**
     * The version.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @param  PageVersionRecord  $pageVersionNumber  The version of it the path names.
     */
    public function __invoke(Page|PageForAudience $pageId, PageVersionRecord $pageVersionNumber): PageVersion
    {
        return $this->answers->versions(PageForAudience::pageOf($pageId), [$pageVersionNumber])[0];
    }
}
