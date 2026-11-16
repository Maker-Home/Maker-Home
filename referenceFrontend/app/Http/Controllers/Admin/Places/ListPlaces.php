<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools` and `GET /admin/areas`: the Tools page and the Areas page (docs/design.md ACC-29,
 * ACC-12), each a page of the API's list by name, with each record's shop, its area or whether it is an
 * outside door, and its status. A shop steward is shown their own shop's alone, as the API answers. Add,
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
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $type = PlaceType::of($request);
        $cursor = FormInput::query($request, 'cursor');
        $page = $this->places->page($type, $cursor);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, Places::operation('list', $type), PlaceWords::plural($type));
        }

        return new Response($this->views->make('admin.places.index', [
            'type' => $type,
            'places' => $page['items'],
            'nextCursor' => $page['nextCursor'],
            'cursor' => $cursor,
            'mayManage' => $this->access->holds($type === HardwareLocationType::Tool ? PermissionKey::AccessToolManage : PermissionKey::AccessAreaManage),
            'mayMark' => $this->access->holds(PermissionKey::AccessOutOfServiceMark),
        ])->render());
    }
}
