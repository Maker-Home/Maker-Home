<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Places\PlaceType;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/tools/{toolId}/requirements/{certificationId}` and the same for an area: remove a
 * certification from what the place requires (docs/design.md CERT-2, setToolRequirements,
 * setAreaRequirements), from the "are you sure" on its row of the Requires card. The place is read and its
 * own list sent without that one. One from an area above is that area's, and is not offered here. Where
 * the API asks for a reauthentication, the dialog that confirms it is you is drawn and its one answer sends
 * the act again. Back to the place's page, where a refusal is drawn on the Requires card.
 */
final readonly class RemoveRequirement
{
    /** The form's name on the place's page, whose refusal the Requires card draws. */
    public const string FORM = 'removeRequirement';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  PlaceRequirements  $requirements  What a place requires.
     * @param  UrlGenerator  $urls  The place's page.
     * @param  AdminResponses  $responses  On to the place's page once it is done.
     * @param  FormOutcome  $outcome  Back to the place's page with the refusal on the Requires card, or on to the dialog.
     */
    public function __construct(
        private Places $places,
        private PlaceRequirements $requirements,
        private UrlGenerator $urls,
        private AdminResponses $responses,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, whose path names the place and the certification removed, with the tag it was drawn with.
     *
     * @throws \LogicException When the path names no certification, which the route never leaves out.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        // Read by name: the route's place and its default type stand beside it among the parameters.
        $certificationId = $request->route('certificationId');
        if (! is_string($certificationId)) {
            throw new \LogicException('The route names the certification removed.');
        }
        $backTo = $this->urls->route(PlaceWords::routes($type).'show', ['placeId' => $placeId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, PlaceRequirements::operation($type), self::FORM, $backTo);
        }
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->outcome->refused($request, $place, Places::operation('read', $type), self::FORM, $backTo, [$type->value.'Id' => $placeId]);
        }
        $own = PlaceRequirements::own($place);
        unset($own[$certificationId]);
        $set = $this->requirements->setRequirements($type, $placeId, $own, $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, PlaceRequirements::operation($type), self::FORM, $backTo, PlaceRequirements::pathParameters($type, $placeId));
        }

        return $this->responses->shown($backTo, ShowPlace::REQUIRES);
    }
}
