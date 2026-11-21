<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/new`, `GET /admin/tools/{toolId}/edit` and the same for areas: the form that adds a
 * tool or an area, or edits one (docs/design.md ACC-29, D284, D285): its name, and for a tool the area it
 * belongs to, for an area the area it is inside and its own address. The areas offered are those the
 * person may see that are not retired, drawn as their tree; an area edited is not offered itself, nor
 * any area inside it. The list opens it in a modal, and it is a page of its own with script off. A new
 * one's form carries an idempotency key, so a second press adds nothing more.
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
        $areas = $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $title);
        }

        return new Response($this->views->make('admin.places.form', [
            'type' => $type,
            'title' => $title,
            'place' => $place,
            'areas' => AreaTree::of($areas)->choicesFor($type === HardwareLocationType::Area ? $placeId : null)->rows,
            'idempotencyKey' => $placeId === null ? $this->keys->forForm($request, SavePlace::FORM) : null,
            'etag' => RecordTags::forForm($request, SavePlace::FORM, $place?->etag),
        ])->render());
    }
}
