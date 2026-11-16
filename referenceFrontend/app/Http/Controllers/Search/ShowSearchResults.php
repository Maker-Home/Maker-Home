<?php

declare(strict_types=1);

namespace App\Http\Controllers\Search;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\SearchArea;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Services\Search\GoToEntries;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Search\ResultsGroup;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;

/**
 * `GET /admin/search` and `GET /portal/search`, and the same by POST: the results page of the search box (docs/design.md
 * D212, listSearchGroups). It holds the box at full width, and under it the groups that have lines,
 * under their headings in the server's fixed order, each cut to its own limit with past lines last
 * ({@see ResultsGroup}), each line a link to its record's own page in the same area where the frontend
 * has one, and a last line, "See all", where the group has more than is drawn. Then
 * "Go to", the area's own menu entries that the words match, which works when the server's search does
 * not. The member's area asks for the member's groups alone and adds a line to the directory, where the
 * frontend has a directory page.
 *
 * The box's script asks for this very page as a person types, by POST, with the words in the body and the
 * forgery secret beside them, so no address the browser keeps holds them, and shows its results under the
 * box; a GET reads the words from the address, which a person may keep or share. With
 * nothing typed nothing is asked; with too little typed the page says so and asks nothing. A refusal is
 * drawn in the page in the server's words, so "not set up" and "not working" each say what is so, and
 * every other part of the page works ({@see statusOf()}).
 */
final readonly class ShowSearchResults
{
    /** The route of the member directory's page, which the member's results lead to where it exists. */
    public const string DIRECTORY_ROUTE = 'portal.directory';

    /**
     * @param  ApiClient  $api  The API.
     * @param  GoToEntries  $goTo  The menu's entries that words match.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  Router  $router  Whether the directory's page exists.
     * @param  UrlGenerator  $urls  The directory's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private GoToEntries $goTo,
        private RefusalsForPeople $refusals,
        private Router $router,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query, or in its body for a POST.
     * @param  string  $searchArea  The area, a value of {@see SearchArea}, which the route gives.
     */
    public function __invoke(Request $request, string $searchArea): Response
    {
        $area = SearchArea::from($searchArea);
        $words = $request->isMethod('POST') ? new TypedWords(trim(FormInput::text($request, TypedWords::FIELD))) : TypedWords::from($request);
        $found = null;
        $refusal = null;
        if ($words->askable()) {
            $answer = $this->api->listSearchGroups($words->text, $area->groupsAsked(), ResultsGroup::ASKED);
            if ($answer instanceof Refusal) {
                $refusal = $this->refusals->forPerson($answer, 'listSearchGroups');
            } else {
                $found = [];
                foreach ($answer->items as $item) {
                    $group = ResultsGroup::from($item);
                    if ($group !== null) {
                        $found[] = $group;
                    }
                }
            }
        }
        $directory = $area === SearchArea::Member && $words->askable() && $this->router->has(self::DIRECTORY_ROUTE)
            ? $this->urls->route(self::DIRECTORY_ROUTE, [TypedWords::FIELD => $words->text])
            : null;

        return new Response($this->views->make($area->resultsView(), [
            'area' => $area,
            'words' => $words,
            'found' => $found ?? [],
            'refusal' => $refusal,
            'unavailable' => $refusal?->knownCode() === RefusalCode::Unavailable,
            'goTo' => $words->askable() ? $this->goTo->for($area, $words->text) : [],
            'directory' => $directory,
        ])->render(), self::statusOf($refusal));
    }

    /**
     * The status a search page is answered with. Search that cannot answer now, and words the server
     * will not search for, are states of the page, which is drawn whole and works, so they are answered
     * as a page, as the box's script reads it while a person types; any other refusal is answered as every
     * screen answers it.
     *
     * @param  ?ShownRefusal  $refusal  The server's refusal, or null where it answered.
     */
    public static function statusOf(?ShownRefusal $refusal): int
    {
        if ($refusal === null || in_array($refusal->knownCode(), [RefusalCode::Unavailable, RefusalCode::Malformed], true)) {
            return 200;
        }

        return AdminAnswers::statusOf($refusal);
    }
}
