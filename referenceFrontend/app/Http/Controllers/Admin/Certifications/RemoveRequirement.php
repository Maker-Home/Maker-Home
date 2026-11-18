<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Places\PlaceType;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/tools/{toolId}/requirements/{certificationId}` and the same for an area: remove a
 * certification from what the place requires (docs/design.md CERT-2, setToolRequirements,
 * setAreaRequirements), from the "are you sure" on its row of the Requires card. The place is read and its
 * own list sent without that one. One from an area above is that area's, and is not offered here. Where
 * the API asks for a reauthentication, the dialog that confirms it is you is drawn and its one answer sends
 * the act again. Back to the place's page.
 */
final readonly class RemoveRequirement
{
    /**
     * @param  Places  $places  The tools and areas.
     * @param  PlaceRequirements  $requirements  What a place requires.
     * @param  UrlGenerator  $urls  The place's page.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private Places $places,
        private PlaceRequirements $requirements,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $certificationId  The certification removed, from the path.
     */
    public function __invoke(Request $request, string $certificationId): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->answers->actionRefused($place, Places::operation('read', $type), [$type->value.'Id' => $placeId], $request);
        }
        $own = PlaceRequirements::own($place);
        unset($own[$certificationId]);
        $set = $this->requirements->set($type, $placeId, $own);
        if ($set instanceof Refusal) {
            return $this->answers->actionRefused($set, PlaceRequirements::operation($type), PlaceRequirements::pathParameters($type, $placeId), $request);
        }

        return $this->answers->done($this->urls->route(PlaceWords::routes($type).'show', ['placeId' => $placeId]), 'Certification removed. It is no longer asked here.');
    }
}
