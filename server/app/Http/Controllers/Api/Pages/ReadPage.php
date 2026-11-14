<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Resources\Pages\PageContent;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Support\Api\StandardRefusals;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * Read a page for a set of people (docs/design.md CNT-1, CNT-2): its title, its body and its files, as it
 * stands. A caller outside the set is refused with `audienceExcludes`, which names the set the page is
 * for, since a page is no person's record and its being there is no secret (decision 52 of the plan). A
 * page for everyone is read with readPublicPage, and a retired page by nobody.
 */
final readonly class ReadPage
{
    /**
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(private PageAnswers $answers) {}

    /**
     * The page.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @return PageContent|Refusal A refusal with code `notFound` for a retired page.
     */
    public function __invoke(Page|PageForAudience $pageId): PageContent|Refusal
    {
        if ($pageId instanceof PageForAudience) {
            return $this->answers->content($pageId->page, $pageId->current);
        }

        return $pageId->retired_at === null ? $this->answers->content($pageId) : StandardRefusals::notFound();
    }
}
