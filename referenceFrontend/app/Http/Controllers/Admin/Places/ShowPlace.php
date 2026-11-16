<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/tools/{toolId}` and `GET /admin/areas/{areaId}`: a tool's page and an area's (docs/design.md
 * ACC-29, ACC-12, HW-5): its facts and its status, and a Hardware card of each piece located there with
 * its status and its demonstration, where the API gives the person the hardware, with Add hardware here.
 */
final readonly class ShowPlace
{
    /**
     * @param  Places  $places  The tools and areas.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), PlaceWords::noun($type));
        }

        return new Response($this->views->make('admin.places.show', [
            'place' => $place,
            'now' => $this->clock->now(),
            'mayManage' => $this->access->holds($type === HardwareLocationType::Tool ? PermissionKey::AccessToolManage : PermissionKey::AccessAreaManage),
            'mayMark' => $this->access->holds(PermissionKey::AccessOutOfServiceMark),
            'mayAddHardware' => $this->access->holds(PermissionKey::AccessHardwareManage),
        ])->render());
    }
}
