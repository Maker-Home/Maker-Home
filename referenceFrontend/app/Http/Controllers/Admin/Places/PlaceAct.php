<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/tools/{toolId}/outOfService` and `DELETE /admin/tools/{toolId}`, and the same for areas:
 * return it to service, or retire it (docs/design.md ACC-12, ACC-29), each sent from its "are you sure"
 * box, and go back to the place's page, which draws it deleted or back in service, keeping the list it was
 * opened from. The route says which by its default `act`. A refusal, such as hardware still located there, is
 * shown in the API's words inside the part the press redraws: the list, or all under the page's head. A
 * press from the list comes back to the list (App\Http\Middleware\BackToPlaces).
 *
 * An area is deleted from its own dialog (ShowRetireArea), which sends the area that takes what uses it as
 * `moveTo`, where it asks, and, from Delete it anyway, that a double booking there is saved. A refusal goes
 * back to that dialog, drawn in it, and once deleted the browser goes to the area's page, which draws it
 * deleted, or back to the list it was pressed on.
 */
final readonly class PlaceAct
{
    /** The name a refusal of either act carries, which the list and the page draw inside the part the act redraws. */
    public const string FORM = 'placeAct';

    /** The name a refusal of the dialog that deletes an area carries, which the dialog draws. */
    public const string RETIRE_FORM = 'retireArea';

    /** The field that marks a press as sent from the dialog that deletes an area. */
    public const string DIALOG_FIELD = 'fromDialog';

    /** The field Delete it anyway sends, which saves a double booking at the area that takes a coming event. */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  The page to go back to.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the part it is drawn in.
     */
    public function __construct(
        private Places $places,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $retiring = $request->route('act') === 'retire';
        if ($retiring && $type === HardwareLocationType::Area && FormInput::sent($request, self::DIALOG_FIELD) !== null) {
            return $this->retireFromDialog($request, $placeId);
        }
        $operation = Places::operation($retiring ? 'retire' : 'returnToService', $type);
        $backTo = $this->urls->route($routes.'show', ['placeId' => $placeId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, $operation, self::FORM, $backTo);
        }
        $done = $retiring ? $this->places->retirePlace($type, $placeId, $etag) : $this->places->returnPlaceToService($type, $placeId, $etag);
        if ($done instanceof Refusal) {
            return $this->outcome->refused($request, $done, $operation, self::FORM, $backTo, [($type->value).'Id' => $placeId]);
        }

        return $this->answers->done($backTo, $retiring ? PlaceWords::noun($type).' deleted. It is kept in the history and can no longer be used.' : 'Access allowed again. Scans there are checked as usual.');
    }

    /**
     * Delete an area from its dialog, with the area that takes what is inside where one was chosen.
     *
     * @param  Request  $request  The dialog's form, with `moveTo` and the tag it was drawn with.
     * @param  string  $placeId  The area.
     */
    private function retireFromDialog(Request $request, string $placeId): RedirectResponse
    {
        $kept = OpenedFrom::kept($request);
        $backTo = $this->urls->route('admin.areas.retire.confirm', ['placeId' => $placeId, ...$kept]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireArea', self::RETIRE_FORM, $backTo);
        }
        $done = $this->places->retirePlace(HardwareLocationType::Area, $placeId, $etag, FormInput::filled($request, 'moveTo'), FormInput::sent($request, self::DOUBLE_BOOKING) !== null);
        if ($done instanceof Refusal) {
            return $this->outcome->refused($request, $done, 'retireArea', self::RETIRE_FORM, $backTo, ['areaId' => $placeId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.areas.show', ['placeId' => $placeId, ...$kept]), 'Area deleted. It is kept in the history and can no longer be used.');
    }
}
