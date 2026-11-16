<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\Shop;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/new`, `GET /admin/tools/{toolId}/edit` and the same for areas: the form that adds a
 * tool or an area, or edits one (docs/design.md ACC-29): its name, its shop of those the person may see,
 * and for a tool the area it stands in, for an area whether it is an outside door. The list opens it in a
 * modal, and it is a page of its own with script off. A new one's form carries an idempotency key, so a
 * second press adds nothing more.
 */
final readonly class ShowPlaceForm
{
    /**
     * @param  Places  $places  The record edited, and the choices.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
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
        $placeId = PlaceType::id($request);
        $title = $placeId === null ? 'Add '.PlaceWords::one($type) : 'Edit '.PlaceWords::one($type);
        $place = $placeId === null ? null : $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), $title);
        }
        $shops = $this->places->shops();
        if ($shops instanceof Refusal) {
            return $this->pages->refusedPage($shops, 'listShops', $title);
        }
        $areas = $type === HardwareLocationType::Tool ? $this->places->all(HardwareLocationType::Area) : [];
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $title);
        }

        return new Response($this->views->make('admin.places.form', [
            'type' => $type,
            'title' => $title,
            'place' => $place,
            'shops' => array_values(array_filter($shops, static fn (Shop $shop): bool => $shop->retiredAt === null)),
            'areas' => array_values(array_filter($areas, static fn (PlaceShown $area): bool => ! $area->retired)),
            'idempotencyKey' => $placeId === null ? $this->keys->forForm($request, SavePlace::FORM) : null,
        ])->render());
    }
}
