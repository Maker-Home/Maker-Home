<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\LocationChoice;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/edit`: a piece of hardware's one Edit (docs/design.md HW-5, ACC-24,
 * R519, INT-14), a form's own page that the Hardware page opens in a modal ({@see ChangeHardware}): its
 * Name; its Location, one choice of the areas the person may see that are not retired, drawn as their tree
 * with each area's tools beneath it, or None, with where it is now chosen; Reads, a tick for each type of
 * credential; and its Screen, a layout and named lines, or, for a type that states its layouts, one choice of
 * them. Retired hardware is not changed: the browser is sent to the Hardware page.
 *
 * Every group is drawn disabled with the kit's sentence for a person who may not manage hardware, and
 * Location also for one who may not see the tools and the areas, whose lists are then not read; the
 * piece's place is then said in words.
 */
final readonly class ShowChangeHardware
{
    /**
     * @param  ApiClient  $api  The piece.
     * @param  Places  $places  The tools and areas to choose from.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  Whether the person may manage hardware, and see the places it goes to.
     * @param  UrlGenerator  $urls  The Hardware page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private AdminAnswers $pages,
        private AdminFeedback $feedback,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form, or the Hardware page for hardware that is retired.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): Response|RedirectResponse
    {
        $piece = $this->api->readHardware($hardwareId);
        if ($piece instanceof Refusal) {
            return $this->pages->refusedPage($piece, 'readHardware', 'Edit hardware');
        }
        if ($piece->state === HardwareState::Retired) {
            return new RedirectResponse($this->urls->route('admin.hardware.index'), 303);
        }
        $places = null;
        if ($this->access->holds(PermissionKey::AccessHardwareManage) && ChangeHardware::mayPlace($this->access)) {
            $choices = [];
            foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
                $read = $this->places->all($type);
                if ($read instanceof Refusal) {
                    return $this->pages->refusedPage($read, Places::operation('list', $type), 'Edit hardware');
                }
                $choices[$type->value] = $read;
            }
            $tools = array_values(array_filter($choices['tool'], static fn (PlaceShown $place): bool => ! $place->retired));
            $places = AreaTree::of($choices['area'])->choicesFor(null)->withTools($tools);
        }
        $location = $piece->location === null ? '' : ($piece->location->type instanceof HardwareLocationType ? LocationChoice::value($piece->location->type, $piece->location->id) : $piece->location->type.':'.$piece->location->id);

        return new Response($this->views->make('admin.hardware.edit', [
            'piece' => $piece,
            'etag' => RecordTags::forForm($request, ChangeHardware::FORM, $piece->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'places' => $places,
            'location' => $location,
            'reads' => ChangeHardware::readValues($piece),
            'layouts' => HardwareWords::layouts($piece),
            'lines' => ChangeHardware::MOST_LINES,
            'mayManage' => $this->access->holds(PermissionKey::AccessHardwareManage),
        ])->render());
    }
}
