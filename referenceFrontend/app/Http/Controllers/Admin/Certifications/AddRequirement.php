<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Places\PlaceType;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/tools/{toolId}/requirements` and the same for an area: add a certification to what the
 * place requires (docs/design.md CERT-2, setToolRequirements, setAreaRequirements). The operation takes
 * the place's own list whole, so the place is read and its list sent with the one chosen added: for an
 * area, marked as required where the box was ticked. The API asks for a recent reauthentication
 * (SEC-59), so the first answer may draw the dialog that confirms it is you over the form's page, and its
 * one answer sends the form again. Back to the place's page.
 */
final readonly class AddRequirement
{
    /** The form's name on its page. */
    public const string FORM = 'addRequirement';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  PlaceRequirements  $requirements  What a place requires.
     * @param  UrlGenerator  $urls  The place's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private Places $places,
        private PlaceRequirements $requirements,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `certificationId`, for an area `required`, and the tag it was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $backTo = $this->urls->route($routes.'requirements.new', ['placeId' => $placeId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, PlaceRequirements::operation($type), self::FORM, $backTo);
        }
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->outcome->refused($request, $place, Places::operation('read', $type), self::FORM, $backTo);
        }
        $own = PlaceRequirements::own($place);
        $own[FormInput::text($request, 'certificationId')] = $type === HardwareLocationType::Tool || FormInput::ticked($request, 'required');
        $set = $this->requirements->setRequirements($type, $placeId, $own, $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, PlaceRequirements::operation($type), self::FORM, $backTo, PlaceRequirements::pathParameters($type, $placeId));
        }

        return $this->outcome->done($request, $this->urls->route($routes.'show', ['placeId' => $placeId, ...OpenedFrom::keptOrSent($request)]), 'Certification added. Scans here are checked against it from now on.');
    }
}
