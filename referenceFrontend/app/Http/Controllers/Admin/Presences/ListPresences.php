<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Presences;

use App\ApiClient\AccessArea;
use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Hardware\PresenceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/presences`: the admin's Who's here page (listPresences, docs/design.md HW-10, SEC-67):
 * everyone the server answers as in the building, in its order, read a page at a time up to
 * {@see MOST_PAGES} pages, each with their name, their area and their last scan. A name links to the
 * person's page only where the answer gives the person's id. Where the person may see areas and there
 * are two or more at the top that are not retired, links above the table filter by one, All first, each
 * redrawing the list ({@see LIST}) and following in the address (`areaId`). The list is the one read as
 * the page was loaded, and the browser's reload reads it again. A refused list is drawn in the list's place, in the server's
 * words, on a page answered with the status that refusal has on every screen.
 */
final readonly class ListPresences
{
    /** The part of the page that holds the filters and the list, which each filter redraws. */
    public const string LIST = 'presenceList';

    /** The most pages of the roster read for one page. */
    public const int MOST_PAGES = 5;

    /** The people on one page read: the largest page the API gives. */
    private const int PAGE_SIZE = 200;

    /** The most areas read for the filters. */
    private const int AREAS = 200;

    /** The operation the roster is read by. */
    private const string OPERATION = 'listPresences';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may see areas.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The addresses of the filters.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the area filtered by in its query.
     */
    public function __invoke(Request $request): Response
    {
        $asked = $request->query('areaId');
        $areaId = is_string($asked) && $asked !== '' ? $asked : null;
        $presences = [];
        $refused = null;
        $cursor = null;
        $pages = 0;
        do {
            $this->access->token();
            $page = $this->pool->listPresences(areaId: $areaId, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                $refused = $this->refusals->forPerson($page, self::OPERATION);
                break;
            }
            array_push($presences, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return new Response($this->views->make('admin.presences.index', [
            'presences' => $refused === null ? $presences : null,
            'more' => $refused === null && $cursor !== null,
            'listRefusal' => $refused,
            'chips' => $refused === null ? $this->chips($areaId) : [],
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }

    /**
     * The links that filter by an area at the top, All first: none where the person may not call listAreas,
     * the areas cannot be read, or fewer than two are at the top and not retired.
     *
     * @param  ?string  $areaId  The area filtered by now; null for all.
     * @return list<array{label: string, href: string, current: bool}>
     */
    private function chips(?string $areaId): array
    {
        if (! $this->access->mayCall('listAreas')) {
            return [];
        }
        $areas = $this->pool->listAreas(limit: self::AREAS)->answer();
        if (! $areas instanceof AccessAreaList) {
            return [];
        }
        $top = array_values(array_filter($areas->items, static fn (AccessArea $area): bool => $area->parent === null && $area->retiredAt === null));
        if (count($top) < 2) {
            return [];
        }
        $chips = [['label' => PresenceWords::ALL, 'href' => $this->urls->route('admin.presences'), 'current' => $areaId === null]];
        foreach ($top as $area) {
            $chips[] = ['label' => $area->name, 'href' => $this->urls->route('admin.presences', ['areaId' => $area->id]), 'current' => $areaId === $area->id];
        }

        return $chips;
    }
}
