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
 * Read a page for everyone (docs/design.md CNT-1): its title, its body and its files, as it stands. Anyone
 * may read it. A page for a set of people is not read here, and is answered not found, as a retired page
 * is: a person in the set reads it with readPage.
 */
final readonly class ReadPublicPage
{
    /**
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(private PageAnswers $answers) {}

    /**
     * The page.
     *
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @return PageContent|Refusal A refusal with code `notFound` for a page that is not for everyone.
     */
    public function __invoke(Page|PageForAudience $pageId): PageContent|Refusal
    {
        return $pageId instanceof Page && $pageId->retired_at === null ? $this->answers->content($pageId) : StandardRefusals::notFound();
    }
}
