<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/pages`: the pages listed in the menu that the person may read (docs/design.md POR-15,
 * `listDocuments`), by title, each a link to the page, a page of them at a time with a link to the next. One call. A page the
 * person is not among those it is for is not listed. With none it says so.
 */
final readonly class ShowPages
{
    /** The page's title. */
    public const string TITLE = 'Pages';

    /** The query's field that carries the cursor of the next page of the list. */
    public const string CURSOR_FIELD = 'cursor';

    /** How many pages one page of the list shows. */
    public const int PAGE_SIZE = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose query may carry the cursor of the next page.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, self::CURSOR_FIELD);
        $pages = $this->api->listDocuments(true, $cursor !== null && $cursor !== '' ? $cursor : null, self::PAGE_SIZE);

        return new Response($this->views->make('portal.pages.index', [
            'pages' => $pages instanceof Refusal ? [] : $pages->items,
            'nextCursor' => $pages instanceof Refusal ? null : $pages->nextCursor,
            'refused' => $pages instanceof Refusal ? $this->refusals->forPerson($pages, 'listDocuments') : null,
        ])->render());
    }
}
