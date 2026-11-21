<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/areas/{areaId}/hours/edit`: Edit hours, from the Hours card on an area's page
 * (docs/design.md ACC-16): the area (readArea), whose read gives its own weekly hours. It carries the
 * area's version tag as this view read it ({@see RecordTags}). A form's own page: the area's page opens
 * it in a modal.
 */
final readonly class ShowAreaHours
{
    /**
     * @param  Places  $places  The tools and areas.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $place = $this->places->read(HardwareLocationType::Area, PlaceType::requiredId($request));
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, 'readArea', 'Edit hours');
        }

        return new Response($this->views->make('admin.places.hoursForm', ['place' => $place, 'etag' => RecordTags::forForm($request, SetAreaHours::FORM, $place->etag)])->render());
    }
}
