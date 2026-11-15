<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Resources\Pages\PageContent;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Support\Pages\PageForAudience;

/**
 * Read any page as it stands, for the admins who look after pages (docs/design.md CNT-1, CNT-4): its
 * title, its body, its audience and its files, whoever it is for and whether or not the caller is in its
 * audience, so an admin can open a file they attached and find its id again. A retired page is answered
 * as it stands, with no files.
 */
final readonly class ReadManagedPage
{
    /**
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(private PageAnswers $answers) {}

    /**
     * The page.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     */
    public function __invoke(Page|PageForAudience $pageId): PageContent
    {
        if ($pageId instanceof PageForAudience) {
            return $this->answers->content($pageId->page, $pageId->current);
        }

        return $this->answers->content($pageId);
    }
}
