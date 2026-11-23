<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/areas/{areaId}/requirements`: Save, on the form of an area's Edit requirements
 * (docs/design.md ACC-30, setAreaRequirements). The operation takes the area's certifications and its
 * requirements in one call, so the area is read and its own certifications sent as they stand, with the
 * rows whole, in their order ({@see RequirementRows}), only where the form's hidden field says it drew them,
 * so a post without it leaves the list as it is and never clears it. Both go with the area's version tag the form was
 * drawn with ({@see RecordTags}), so a list someone else changed meanwhile is refused in the API's words
 * and never undone. The API asks for a recent reauthentication, so the first answer may draw the dialog that
 * confirms it is you over the form's page, and its one answer sends the form again. A refusal of one row,
 * which the API names by its place in what was sent, is drawn on that row. Back to the area's page. A press
 * of "+ Add requirement" or a row's Remove sent with script off saves nothing and draws the form again with
 * one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class SetAreaRequirements
{
    /** The form's name on its page. */
    public const string FORM = 'areaRequirements';

    /** What the page says once the requirements are saved. */
    private const string DONE = 'Requirements saved.';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  PlaceRequirements  $requirements  What a place requires.
     * @param  UrlGenerator  $urls  The area's page and the form's.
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
     * @param  Request  $request  The form, with the rows of `requirements`, their hidden field, and the tag it was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $areaId = PlaceType::requiredId($request);
        $backTo = $this->urls->route('admin.areas.requirements.edit', ['placeId' => $areaId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $requirements = Omitted::Field;
        if ($request->request->has(RequirementRows::DRAWN)) {
            $sent = RequirementRows::sent($request);
            // Numbered as they are sent, so a refusal the API names by a row's place is drawn on that row.
            $request->merge([RequirementRows::FIELD => $sent]);
            $requirements = RequirementRows::inputs($sent);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setAreaRequirements', self::FORM, $backTo);
        }
        $place = $this->places->read(HardwareLocationType::Area, $areaId);
        if ($place instanceof Refusal) {
            return $this->outcome->refused($request, $place, 'readArea', self::FORM, $backTo);
        }
        $set = $this->requirements->setRequirements(HardwareLocationType::Area, $areaId, PlaceRequirements::own($place), $etag, $requirements);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setAreaRequirements', self::FORM, $backTo, PlaceRequirements::pathParameters(HardwareLocationType::Area, $areaId));
        }

        return $this->outcome->done($request, $this->urls->route('admin.areas.show', ['placeId' => $areaId]), self::DONE);
    }
}
