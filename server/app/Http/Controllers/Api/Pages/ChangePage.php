<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\Pages\ChangePageRequest;
use App\Http\Resources\Pages\PageContent;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageAuthors;
use App\Services\Pages\PageBook;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * Change a page (docs/design.md CNT-1, CNT-4): its title, its body or who it is shown to, each sent and
 * nothing else. The page as the change leaves it is kept as its next version, under the person who made
 * it, and the version before is kept as it was. A change that changes nothing makes no version.
 */
final readonly class ChangePage
{
    /**
     * @param  PageBook  $book  The pages.
     * @param  PageAuthors  $authors  Who is changing it.
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(
        private PageBook $book,
        private PageAuthors $authors,
        private PageAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangePageRequest  $request  The change, and the request, which names the caller.
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @return PageContent|Refusal A refusal with code `pageRetired` for a retired page, or
     *                             `unknownReference` for an audience that names nothing on record.
     */
    public function __invoke(ChangePageRequest $request, Page|PageForAudience $pageId): PageContent|Refusal
    {
        $page = PageForAudience::pageOf($pageId);
        $current = $this->book->change($page, $request->change(), $this->authors->of($request));

        return $current instanceof Refusal ? $current : $this->answers->content($page, $current);
    }
}
