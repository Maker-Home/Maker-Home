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
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/tools/{toolId}` and `GET /admin/areas/{areaId}`: a tool's page and an area's (docs/design.md
 * ACC-29, ACC-12, HW-5, D284, D285): its facts and its status, and a Hardware card of each piece located
 * there with its status, the tool session its key holds open and its demonstration, where the API gives
 * the person the hardware, with Add hardware here. A tool's page also says whether it is in use and how
 * its sessions run, and under the Hardware card draws its Sessions card ({@see ToolSessions}, ACC-9). An area's page names the area it is inside, its address and its stewards where the
 * person may see who holds roles, then the areas inside it and its tools. An area's Delete is drawn
 * disabled, saying what the person lacks, where moving what is inside asks a permission they do not hold:
 * deleting an area moves its tools and hardware, and nobody moves through it what they could not move by
 * itself (ACC-29, PRM-7).
 *
 * The page has one Edit ({@see ShowPlaceForm}, {@see ChangePlace}): its own fields, its age rules and an
 * area's hours, which the Age rules and Hours cards show with no press of their own. What stays out of Edit,
 * each for its reason: the Requires card's certifications, with Add and Remove on each, and an area's Edit
 * requirements, are rows of other records, each added or removed by itself; Take out of service and Return
 * to service are acts, with a reason people read, that stop and start the checks at the door; Delete is an
 * act that ends the place and moves what is inside it.
 */
final readonly class ShowPlace
{
    /** The parts Edit's save, Take out of service's save and Return to service redraw (public/assets/parts.js): the head, with its name and its actions, and everything under it, whose statuses follow from its own. */
    public const string WHOLE = 'placeHead placeBody';

    /**
     * The parts the Requires card's Add and Remove redraw: the card, and the head, whose Return to service
     * carries the place's version tag, which every save changes.
     */
    public const string REQUIRES = 'placeHead placeRequires';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  ToolSessions  $sessions  A tool's Sessions card.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClockInterface $clock,
        private ToolSessions $sessions,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), PlaceWords::noun($type));
        }
        $area = $type === HardwareLocationType::Area;
        $tree = null;
        $tools = [];
        $stewards = null;
        if ($area) {
            $areas = $this->places->all(HardwareLocationType::Area);
            if ($areas instanceof Refusal) {
                return $this->pages->refusedPage($areas, 'listAreas', $place->name);
            }
            $tree = AreaTree::of($areas);
            $tools = $this->access->holds(PermissionKey::AccessToolView) ? $this->places->toolsIn($place->id) : [];
            if ($tools instanceof Refusal) {
                return $this->pages->refusedPage($tools, 'listTools', $place->name);
            }
            if ($this->access->holds(PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView)) {
                $stewards = $this->places->stewards();
                if ($stewards instanceof Refusal) {
                    return $this->pages->refusedPage($stewards, 'listPermissionHolders', $place->name);
                }
            }
        }

        $sessions = $area ? null : $this->sessions->of($place->id, $request);
        if ($sessions instanceof RedirectResponse) {
            return $sessions;
        }

        $areaTools = array_values(array_filter($tools, static fn (PlaceShown $tool): bool => $tool->area?->id === $place->id));

        return new Response($this->views->make('admin.places.show', [
            'place' => $place,
            'inside' => $tree === null ? [] : array_values(array_filter(array_column($tree->rows, 'area'), static fn (PlaceShown $one): bool => $one->area?->id === $place->id)),
            'areaTools' => $areaTools,
            'retireWords' => $area ? PlaceWords::retireLacking(array_filter($areaTools, static fn (PlaceShown $tool): bool => ! $tool->retired) !== [], ($place->hardware ?? []) !== [], $this->access->holds(PermissionKey::AccessToolManage), $this->access->holds(PermissionKey::AccessHardwareManage)) : null,
            'tree' => $tree,
            'stewards' => $stewards?->of($place, $tree ?? AreaTree::of([])),
            'now' => $this->clock->now(),
            'mayManage' => $this->access->holds($area ? PermissionKey::AccessAreaManage : PermissionKey::AccessToolManage),
            'mayMark' => $this->access->holds(PermissionKey::AccessOutOfServiceMark),
            'mayAddHardware' => $this->access->holds(PermissionKey::AccessHardwareManage),
            'sessions' => $sessions,
        ])->render());
    }
}
