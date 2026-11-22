<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\SetAreaHoursRequest;
use App\ApiClient\SetAreaHoursRequestHours;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Support\Admin\HoursInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/areas/{areaId}/hours`: Save, on the form of an area's Edit hours (docs/design.md ACC-16,
 * setAreaHours). Every row not left blank is sent whole, as typed ({@see HoursInput}),
 * and the server checks each time: none sent is every hour.
 *
 * The rows go with the area's version tag the form was drawn with ({@see RecordTags}), which also moves
 * when an area above changes its hours, so hours someone else changed meanwhile are refused in the API's
 * words and never undone. The API asks for a recent reauthentication, so the first answer may draw the
 * dialog that confirms it is you over the form's page, and its one answer sends the form again. A refusal
 * of one period, which the API names by its place in what was sent, is drawn beside the row it came from.
 * Back to the area's page. A press of "+ Add hours" or a row's Remove sent with script off saves
 * nothing and draws the form again with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class SetAreaHours
{
    /** The form's name on its page. */
    public const string FORM = 'areaHours';

    /** What the page says once the hours are saved. */
    private const string DONE = 'Hours saved.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The area's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `hours`, each row by its place on the form, and the tag it was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $areaId = PlaceType::requiredId($request);
        $backTo = $this->urls->route('admin.areas.hours.edit', ['placeId' => $areaId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setAreaHours', self::FORM, $backTo);
        }
        $sent = HoursInput::read($request);
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'setAreaHours', self::FORM, $backTo);
        }
        $set = $this->api->setAreaHours($areaId, new SetAreaHoursRequest(array_map(
            static fn (array $period): SetAreaHoursRequestHours => new SetAreaHoursRequestHours($period['dayOfWeek'], $period['opens'], $period['closes']), $sent['periods'])), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, HoursInput::byRow($set, $sent['rows']), 'setAreaHours', self::FORM, $backTo, PlaceRequirements::pathParameters(HardwareLocationType::Area, $areaId));
        }

        return $this->outcome->done($request, $this->urls->route('admin.areas.show', ['placeId' => $areaId]), self::DONE);
    }
}
