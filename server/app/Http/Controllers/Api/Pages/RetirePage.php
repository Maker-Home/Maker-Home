<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Resources\Pages\PageContent;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Pages\PageForAudience;

/**
 * Retire a page (docs/design.md CNT-1, CNT-4): it is shown to nobody from then on, its files are removed,
 * and it and every version of it are kept, for the admins who manage pages. A page retired already is
 * answered as it is.
 */
final readonly class RetirePage
{
    /**
     * @param  PageBook  $book  The pages.
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(
        private PageBook $book,
        private PageAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     */
    public function __invoke(Page|PageForAudience $pageId): PageContent
    {
        return $this->answers->content($this->book->retire(PageForAudience::pageOf($pageId)));
    }
}
