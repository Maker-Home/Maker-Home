<?php

declare(strict_types=1);

namespace App\Http\Controllers\Search;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\SearchArea;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\ListTotal;
use App\Support\Search\SearchGroupAddress;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/search/{searchGroupKey}` and `GET /portal/search/{searchGroupKey}`: "See all", one group's
 * lines of a search, a page at a time, best first (docs/design.md D212, listSearchResults). Next follows
 * the server's cursor; Previous goes back along the cursors of the pages before, which the address
 * carries in `before`, the first page's as an empty value. Every page asks the total, the lines that
 * passed the server's check to its deepest line, and says it beside the links (ADM-1); the server stops
 * at its own deepest line. A group the area does not offer is
 * not found, and words too short to search for go back to the results page, which says so.
 *
 * Where the group steps ({@see SearchArea::steps()}), each line's link carries this page's own address
 * and the line's place among the group's lines, from 1: the lines of the pages before, {@see PAGE} on
 * each, and then its place on this page, so that the record's page steps through the search.
 */
final readonly class ShowSearchGroup
{
    /** The field of the address that carries the cursor of this page. */
    public const string CURSOR = 'cursor';

    /** The field of the address that carries the cursors of the pages before, in order. */
    public const string BEFORE = 'before';

    /** The lines of a page, which the server is asked for by name, so the place of a line is known. */
    public const int PAGE = 50;

    /** The most pages before that an address carries: the server's deepest line is on its fifth page. */
    private const int MOST_BEFORE = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  Redirector  $redirect  Back to the results page.
     * @param  UrlGenerator  $urls  The addresses of the pages beside.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Redirector $redirect,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words, the cursor and the cursors before in its query.
     * @param  string  $searchGroupKey  The group's part of the address ({@see SearchGroupAddress}), which the route holds to them.
     * @param  string  $searchArea  The area, a value of {@see SearchArea}, which the route gives after the path's own.
     *
     * @throws NotFoundHttpException For a group the area does not offer.
     */
    public function __invoke(Request $request, string $searchGroupKey, string $searchArea): Response|RedirectResponse
    {
        $area = SearchArea::from($searchArea);
        $group = SearchGroupAddress::groupOf($searchGroupKey);
        if ($group === null || ! $area->offers($group)) {
            throw new NotFoundHttpException;
        }
        $words = TypedWords::from($request);
        if (! $words->askable()) {
            return $this->redirect->route($area->resultsRoute(), $words->none() ? [] : [TypedWords::FIELD => $words->text]);
        }
        $cursor = self::cursorOf($request);
        $before = self::cursorsBefore($request);
        $answer = $this->api->listSearchResults($group, $words->text, $cursor, self::PAGE, returnTotalSize: true);
        $refusal = $answer instanceof Refusal ? $this->refusals->forPerson($answer, 'listSearchResults') : null;
        $at = fn (?string $pageCursor, array $pagesBefore, bool $absolute = true): string => $this->urls->route($area->groupRoute(), array_filter([
            'searchGroupKey' => SearchGroupAddress::of($group),
            TypedWords::FIELD => $words->text,
            self::CURSOR => $pageCursor,
            self::BEFORE => $pagesBefore === [] ? null : $pagesBefore,
        ], static fn (string|array|null $value): bool => $value !== null), $absolute);
        $previous = null;
        if ($cursor !== null) {
            $back = $before;
            $last = array_pop($back);
            $previous = $at($last === null || $last === '' ? null : $last, $back);
        }
        $next = $answer instanceof Refusal || $answer->nextCursor === null ? null : $at($answer->nextCursor, [...$before, $cursor ?? '']);

        return new Response($this->views->make($area->groupView(), [
            'area' => $area,
            'group' => $group,
            'words' => $words,
            'lines' => $answer instanceof Refusal ? [] : $answer->items,
            'total' => $answer instanceof Refusal ? null : ListTotal::words(count($answer->items), $answer->totalSize, $answer->totalSizeIsMore),
            'refusal' => $refusal,
            'unavailable' => $refusal?->knownCode() === RefusalCode::Unavailable,
            'first' => $cursor === null ? null : $at(null, []),
            'previous' => $previous,
            'next' => $next,
            'stepFrom' => $area->steps($group) ? $at($cursor, $before, false) : null,
            'linesBefore' => $cursor === null ? 0 : max(1, count($before)) * self::PAGE,
        ])->render(), ShowSearchResults::statusOf($refusal));
    }

    /**
     * The cursor of the page asked for, or null for the first.
     *
     * @param  Request  $request  The request.
     */
    private static function cursorOf(Request $request): ?string
    {
        $cursor = $request->query->all()[self::CURSOR] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * The cursors of the pages before this one, in order, the first page's as an empty text; anything
     * that is not a list of texts is taken as none.
     *
     * @param  Request  $request  The request.
     * @return list<string>
     */
    private static function cursorsBefore(Request $request): array
    {
        $before = $request->query->all()[self::BEFORE] ?? [];
        if (! is_array($before)) {
            return [];
        }

        return array_slice(array_values(array_map(static fn (mixed $cursor): string => is_string($cursor) ? $cursor : '', $before)), -self::MOST_BEFORE);
    }
}
