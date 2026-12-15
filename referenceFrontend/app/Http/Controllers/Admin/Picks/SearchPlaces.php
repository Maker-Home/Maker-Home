<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use App\Support\Admin\SessionAccessWords;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/places`: the areas and the tools whose name holds the words searched for, in one list,
 * each saying which it is, for the line of pills of what a class's registrations also unlock (a program's
 * and a session's Access, docs/design.md EVT-34): one page of listAreas and one of listTools, the largest
 * the API gives, without the retired ones, searched by name here, since the lists take no words. The tools
 * are listed only to a person who may also see the areas, whose permission the server checks every place
 * named against, as the session's form always held ({@see PickSearch}).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchPlaces
{
    /** The most of each read: the largest page the API gives. */
    private const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together, with the organization the shell draws.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ApiPool $pool,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add an area or a tool', ['listAreas', 'listTools'], function (string $words): array|Refusal {
            $askedAreas = $this->pool->listAreas(limit: self::PAGE);
            $askedTools = $this->pool->listTools(limit: self::PAGE);
            $areas = $askedAreas->answer();
            $tools = $askedTools->answer();
            if ($areas instanceof Refusal) {
                return $areas;
            }
            if ($tools instanceof Refusal) {
                return $tools;
            }
            $things = [];
            foreach ($areas->items as $area) {
                if ($area->retiredAt === null) {
                    $things[] = ['id' => $area->id, 'name' => $area->name, 'type' => SessionAccessWords::AREA];
                }
            }
            foreach ($tools->items as $tool) {
                if ($tool->retiredAt === null) {
                    $things[] = ['id' => $tool->id, 'name' => $tool->name, 'type' => SessionAccessWords::TOOL];
                }
            }

            return PickSearch::matching($things, $words);
        }, 'listAreas');
    }
}
