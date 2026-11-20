<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/{toolId}/ageLines/edit` and the same for an area: Edit age rules, from the Age rules
 * card on a tool's or an area's page (docs/design.md AGE-4, PRM-13): the place (readTool or readArea),
 * whose read gives every band with its own line, its line in force and the area above that sets it. It
 * carries the place's version tag as this view read it ({@see RecordTags}). A form's own page: the place's
 * page opens it in a modal.
 */
final readonly class ShowAgeLines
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
        $type = PlaceType::of($request);
        $place = $this->places->read($type, PlaceType::requiredId($request));
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), 'Edit age rules');
        }

        return new Response($this->views->make('admin.places.ageLinesForm', ['place' => $place, 'etag' => RecordTags::forForm($request, SetAgeLines::FORM, $place->etag)])->render());
    }
}
