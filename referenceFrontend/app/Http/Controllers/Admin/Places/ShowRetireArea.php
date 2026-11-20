<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/areas/{areaId}/delete`: the dialog that deletes an area (docs/design.md ACC-29). Where
 * anything is inside it, it names the areas, the tools and the hardware that move, as the API read them,
 * and asks "Move what is inside to", offering the areas the person may see that are not deleted, drawn as
 * their tree, never the area itself or one inside it; the API refuses one the person may not manage. It
 * asks the same where the person may not see the tools or the hardware there, since something may be
 * inside. The area's page and the Areas page open it in a modal, and it is a page of its own with script
 * off.
 */
final readonly class ShowRetireArea
{
    /**
     * @param  Places  $places  The area, the areas to choose from and its tools.
     * @param  CurrentPerson  $access  Whether the person may see tools.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        $placeId = PlaceType::requiredId($request);
        $title = 'Delete an area';
        $place = $this->places->read(HardwareLocationType::Area, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, 'readArea', $title);
        }
        $areas = $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $title);
        }
        $seesTools = $this->access->holds(PermissionKey::AccessToolView);
        $tools = $seesTools ? $this->places->toolsIn($placeId) : [];
        if ($tools instanceof Refusal) {
            return $this->pages->refusedPage($tools, 'listTools', $title);
        }
        $inUse = static fn (PlaceShown $one): bool => $one->area?->id === $placeId && ! $one->retired;
        $inside = array_values(array_filter($areas, $inUse));
        $areaTools = array_values(array_filter($tools, $inUse));
        usort($inside, self::byName(...));
        usort($areaTools, self::byName(...));
        $hardware = $place->hardware ?? [];
        $manageable = $this->places->manageableAreas();
        if ($manageable instanceof Refusal) {
            return $this->pages->refusedPage($manageable, 'listAreas', $title);
        }
        $mayTake = array_flip(array_map(static fn (array $row): string => $row['area']->id, AreaTree::of($areas)->choicesFor($placeId)->rows));

        return new Response($this->views->make('admin.places.retire', [
            'place' => $place,
            'inside' => $inside,
            'areaTools' => $areaTools,
            'hardware' => $hardware,
            'unseen' => ! $seesTools || $place->hardware === null,
            'areas' => AreaTree::of(array_values(array_filter($manageable, static fn (PlaceShown $one): bool => isset($mayTake[$one->id]))))->rows,
        ])->render());
    }

    /**
     * Two records in the order of their names.
     *
     * @param  PlaceShown  $one  The first.
     * @param  PlaceShown  $other  The second.
     */
    private static function byName(PlaceShown $one, PlaceShown $other): int
    {
        return [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id];
    }
}
