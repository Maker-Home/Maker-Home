<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\Pages\CreatePageRequest;
use App\Http\Resources\Pages\PageContent;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageAuthors;
use App\Services\Pages\PageBook;
use App\Support\Refusal;

/**
 * Make a page (docs/design.md CNT-1, CNT-4, CNT-6): its title, its body and who it is shown to, kept as its
 * first version under the person who made it. A page that was kept before is entered this way, by hand.
 * The idempotency key is required, so a page sent twice is made once.
 */
final readonly class CreatePage
{
    /**
     * @param  PageBook  $book  The pages.
     * @param  PageAuthors  $authors  Who is making it.
     * @param  PageAnswers  $answers  The answer.
     */
    public function __construct(
        private PageBook $book,
        private PageAuthors $authors,
        private PageAnswers $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  CreatePageRequest  $request  The page, and the request, which names the caller.
     * @return PageContent|Refusal A refusal with code `unknownReference` for an audience that names
     *                             nothing on record.
     */
    public function __invoke(CreatePageRequest $request): PageContent|Refusal
    {
        $page = $this->book->create($request->writing(), $this->authors->of($request));

        return $page instanceof Refusal ? $page : $this->answers->content($page);
    }
}
