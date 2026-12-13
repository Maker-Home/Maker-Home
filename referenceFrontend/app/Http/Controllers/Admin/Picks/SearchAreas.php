<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/areas`: the areas whose name holds the words searched for, for a line of pills
 * that adds one (a plan's Areas, docs/design.md MEM-3, ACC-16): every area the person may see that is not
 * retired, read as the plan's form reads them ({@see Places::all()}), and searched by name here, since the
 * list takes no words ({@see PickSearch}). It is the areas alone, where admin.picks.places lists the
 * tools beside them.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchAreas
{
    /**
     * @param  Places  $places  The areas.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private Places $places,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add an area', ['listAreas'], function (string $words): array|Refusal {
            $areas = $this->places->all(HardwareLocationType::Area);
            if ($areas instanceof Refusal) {
                return $areas;
            }

            return PickSearch::matching(array_map(static fn (PlaceShown $area): array => ['id' => $area->id, 'name' => $area->name, 'type' => null], $areas), $words);
        }, 'listAreas');
    }
}
