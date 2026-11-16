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
use App\Support\Admin\FormInput;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools` and `GET /admin/areas`: the Tools page and the Areas page (docs/design.md ACC-29,
 * ACC-12, D284, D285). The Tools page is a page of the API's list by name, with each tool's area and its
 * status. The Areas page reads every area, as its forms do, and draws them as their tree, each under the
 * area it is inside, with its address, its stewards where the person may see who holds roles, and its
 * status. An area's steward is shown their own area and what is inside it alone, as the API answers. Add,
 * Edit and Retire are drawn where the person may manage them, and Take out of service and Return to
 * service where they may mark them.
 */
final readonly class ListPlaces
{
    /**
     * @param  Places  $places  The tools and areas.
     * @param  CurrentPerson  $access  What the person may do.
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
     * @param  Request  $request  The request, with the Tools page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $type = PlaceType::of($request);
        $tools = $type === HardwareLocationType::Tool;
        $cursor = $tools ? FormInput::query($request, 'cursor') : null;
        $page = $tools ? $this->places->page($type, $cursor) : ['items' => [], 'nextCursor' => null];
        $areas = $tools ? [] : $this->places->all($type);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, Places::operation('list', $type), PlaceWords::plural($type));
        }
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, Places::operation('list', $type), PlaceWords::plural($type));
        }
        $stewards = null;
        if (! $tools && $this->access->holds(PermissionKey::SystemRoleView)) {
            $stewards = $this->places->stewards();
            if ($stewards instanceof Refusal) {
                return $this->pages->refusedPage($stewards, 'listPermissionHolders', PlaceWords::plural($type));
            }
        }

        return new Response($this->views->make('admin.places.index', [
            'type' => $type,
            'places' => $page['items'],
            'tree' => $tools ? null : AreaTree::of($areas),
            'stewards' => $stewards,
            'nextCursor' => $page['nextCursor'],
            'cursor' => $cursor,
            'mayManage' => $this->access->holds($tools ? PermissionKey::AccessToolManage : PermissionKey::AccessAreaManage),
            'mayMark' => $this->access->holds(PermissionKey::AccessOutOfServiceMark),
        ])->render());
    }
}
