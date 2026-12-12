<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Places\PlaceType;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools/{toolId}/requirements/new` and the same for an area: Add, from the Requires card on
 * a tool's or an area's page (docs/design.md CERT-2): the place (readTool or readArea), and the
 * certifications to choose from (listCertifications), those not deleted that it does not list already.
 * For an area, whether it marks the one added as required, so that nobody enters it or uses anything
 * inside it without it. Two calls. A form's own page: the place's page opens it in a modal.
 */
final readonly class ShowAddRequirement
{
    /** How many certifications are offered: the largest page the API gives. */
    private const int CERTIFICATIONS_READ = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Places  $places  The tools and areas.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The certifications' refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Places $places,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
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
        // The place and the certifications, together with the organization.
        $askedCertifications = $this->pool->listCertifications(limit: self::CERTIFICATIONS_READ);
        $place = $this->places->read($type, PlaceType::requiredId($request));
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), 'Add certification');
        }
        $own = PlaceRequirements::own($place);
        $certifications = $askedCertifications->answer();

        return new Response($this->views->make('admin.certifications.requirementForm', [
            'place' => $place,
            'routes' => PlaceWords::routes($type),
            'certifications' => $certifications instanceof Refusal ? [] : array_values(array_filter($certifications->items,
                static fn (Certification $one): bool => $one->retiredAt === null && ! array_key_exists($one->id, $own))),
            'certificationsRefusal' => $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : null,
        ])->render());
    }
}
