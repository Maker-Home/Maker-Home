<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiClient;
use App\ApiClient\AreaRequirement;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/areas/{areaId}/requirements/edit`: Edit requirements, from the Requires card on an area's
 * page (docs/design.md ACC-30): the area (readArea), whose read gives its own requirements and those from
 * each area above, and the agreements to choose from (listDocuments, `signing`), the documents that must be
 * signed and are not retired, with any the area lists already ({@see RequirementRows::choices()}). Two
 * calls. It carries the area's version tag as this view read it ({@see RecordTags}). A form's own page: the
 * area's page opens it in a modal.
 */
final readonly class ShowAreaRequirements
{
    /** How many agreements are offered: the largest page the API gives. */
    private const int AGREEMENTS_READ = 200;

    /** The page's title. */
    private const string TITLE = 'Edit requirements';

    /**
     * @param  ApiClient  $api  The API.
     * @param  Places  $places  The tools and areas.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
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
            return $this->pages->refusedPage($place, 'readArea', self::TITLE);
        }
        $agreements = $this->api->listDocuments(signing: true, limit: self::AGREEMENTS_READ);
        if ($agreements instanceof Refusal) {
            return $this->pages->refusedPage($agreements, 'listDocuments', self::TITLE);
        }
        $own = self::own($place->areaRequirements ?? []);

        return new Response($this->views->make('admin.places.requirementsForm', [
            'place' => $place,
            'own' => $own,
            'agreements' => RequirementRows::choices($agreements->items, $own),
            'etag' => RecordTags::forForm($request, SetAreaRequirements::FORM, $place->etag),
        ])->render());
    }

    /**
     * The area's own requirements, in order: those an area above lists are that area's and are left out.
     *
     * @param  list<AreaRequirement>  $requirements  The area's requirements, as read.
     * @return list<AreaRequirement>
     */
    public static function own(array $requirements): array
    {
        return array_values(array_filter($requirements, static fn (AreaRequirement $one): bool => $one->from === null));
    }
}
