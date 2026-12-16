<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/{toolId}/out-of-service` and the same for an area: the form that takes it out of
 * service (docs/design.md ACC-12, R598), which asks the reason, one line that a reader there shows to
 * whoever scans. For one out of service already, it changes the reason.
 */
final readonly class ShowMarkPlace
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Places  $places  The record marked.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private Places $places,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), 'Stop access at '.PlaceWords::one($type));
        }

        return new Response($this->views->make('admin.places.mark', ['place' => $place])->render());
    }
}
