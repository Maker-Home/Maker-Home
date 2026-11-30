<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareState;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\LocationChoice;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware/{hardwareId}`: a piece of hardware's page, which is its form (docs/design.md HW-5,
 * ACC-24, R519, INT-14, ADM-1, ADM-16, D317), under its head. Opened from the Hardware page, its head steps
 * through that list ({@see Stepping}, with readHardwareNeighbors asked once the piece is given) and Back leads
 * to the list; opened from another page of the admin screens, as a key's, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to the Hardware page. Every link and form of
 * the page that comes back to it carries where it was opened from, so a press keeps its stepping.
 *
 * Its one section, Details, holds the piece's own fields, open and filled in, which the head's Save sends
 * ({@see ChangeHardware}): its Name; its Location, one choice of the areas the person may see that are not
 * retired, drawn as their tree with each area's tools beneath it, or None; Reads, a tick for each type of
 * credential; and its Screen, a layout and named lines, or, for a type that states its layouts, one choice of
 * them. Beside them, as text, what the server works out or what is set elsewhere: its type, its status and
 * when it was last seen, its key, the version of its software with an update pending or not taken, the faults
 * it reports, and its demonstration. Every field is drawn disabled with the kit's sentence for a person who
 * may not call changeHardware, and Location also for one who may not set the location or list the tools and
 * the areas, whose lists are then not read; the piece's place is then said in words. A retired piece has no
 * form: no Save, no More, and every field drawn disabled.
 *
 * More holds every act the piece's row held: Set up (a piece with no working key) and Replace key, whose
 * answers show the key once, each a whole page of its own; Revoke key, Install update and Start a
 * demonstration, each a form in a modal; End the demonstration and Delete, each behind its "are you sure".
 * Each is drawn disabled with its words where the person may not make its call, Set up also while the
 * building network's setting is empty ({@see self::BUILDING_NETWORK}, read only where Set up is offered and
 * the person may read settings), and Install update while no release of the piece's type is on file (read
 * only where Install update is offered). A legacy piece (SEC-68) carries a red status, Plain HTTP, for
 * everyone who sees it, with the words that its calls are refused where the setting was read and is off,
 * read only for such a piece and a person who may read settings; its type draws no layout, so the page
 * draws no Screen for it. Each press that moves the piece's version tag redraws the head and
 * the part that holds the form ({@see self::DETAILS}), so the page asks first where the form holds a change.
 *
 * For a piece whose type asks the access check, the card Recent activity lists the last hooks sent to it and
 * the last entries of the access record from it ({@see HardwareActivity}).
 */
final readonly class ShowHardware
{
    /** What Unlock says, disabled, to a person who may not unlock hardware. */
    public const string UNLOCK_NOT_HELD = 'You need permission to unlock hardware';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'hardwareForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'hardwareHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'hardwareDetails';

    /**
     * The parts Save, Discard and every act in More redraw (public/assets/parts.js): the head, whose title and
     * More they change, and the part that holds the form, drawn again from the piece as it stands with its new
     * version tag; where it holds changes not saved, the page asks first.
     */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** The name Set up, Replace key, End the demonstration and Delete carry as a form, so their refusal is said on the page. */
    public const string ACT_FORM = 'hardwareAct';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Hardware';

    /** What Install update says, drawn disabled, where no release of the piece's type is on file. */
    public const string UPLOAD_FIRST = 'Upload a release first';

    /** What Set up says, drawn disabled, to a person who may not make API keys. */
    public const string MAKE_KEYS_NOT_HELD = "Your roles don't let you make API keys";

    /** What Replace key and Revoke key say, drawn disabled, to a person who may not manage API keys. */
    public const string MANAGE_KEYS_NOT_HELD = "Your roles don't let you manage API keys";

    /** What Set up says, drawn disabled, while the building network's setting is empty. */
    public const string NO_BUILDING_NETWORK = 'Set the building network first';

    /** The setting that lists the building network's ranges. */
    public const string BUILDING_NETWORK = 'buildingNetworkRanges';

    /**
     * @param  ApiClient  $api  The piece, and the building network's setting.
     * @param  Places  $places  The tools and areas to choose from.
     * @param  HardwareReads  $reads  The releases of the piece's type.
     * @param  HardwareActivity  $activity  The card Recent activity, of a piece whose type asks the access check.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  Whether the person may manage hardware, see the places it goes to, and read settings.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  ClockInterface  $clock  Now, for how long ago the piece was last seen.
     * @param  UrlGenerator  $urls  The Hardware page, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private HardwareReads $reads,
        private HardwareActivity $activity,
        private AdminAnswers $pages,
        private AdminFeedback $feedback,
        private CurrentPerson $access,
        private Stepping $stepping,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $piece = $this->api->readHardware($hardwareId);
        if ($piece instanceof Refusal) {
            return $this->pages->refusedPage($piece, 'readHardware', self::BACK_TO);
        }
        $retired = $piece->state === HardwareState::Retired;
        $places = null;
        if (! $retired && $this->access->mayCall('setHardwareLocation') && ChangeHardware::mayPlace($this->access)) {
            $choices = [];
            foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
                $read = $this->places->all($type);
                if ($read instanceof Refusal) {
                    return $this->pages->refusedPage($read, Places::operation('list', $type), self::BACK_TO);
                }
                $choices[$type->value] = $read;
            }
            $tools = array_values(array_filter($choices['tool'], static fn (PlaceShown $place): bool => ! $place->retired));
            $places = AreaTree::of($choices['area'])->choicesFor(null)->withTools($tools);
        }
        $location = $piece->location === null ? '' : ($piece->location->type instanceof HardwareLocationType ? LocationChoice::value($piece->location->type, $piece->location->id) : $piece->location->type.':'.$piece->location->id);
        $fieldsOpen = ! $retired && $this->access->mayCall('changeHardware');
        $activity = $this->activity->of($piece, $request);
        if ($activity instanceof RedirectResponse) {
            return $activity;
        }

        return new Response($this->views->make('admin.hardware.show', [
            'piece' => $piece,
            'retired' => $retired,
            // The neighbors are read once the piece is given, and only where the list of hardware opened it.
            'steps' => $this->stepping->steps($request, HardwareList::ROUTE, HardwareList::OPERATION, $hardwareId, 'admin.hardware.show', 'hardwareId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(HardwareList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
            'etag' => RecordTags::forForm($request, ChangeHardware::FORM, $piece->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'places' => $places,
            'location' => $location,
            'reads' => ChangeHardware::readValues($piece),
            'layouts' => HardwareWords::layouts($piece),
            'lines' => ChangeHardware::MOST_LINES,
            'fieldsOpen' => $fieldsOpen,
            'settingsOpen' => ! $retired && $this->access->mayCall('setHardwareSettings'),
            'saveWhyOff' => $fieldsOpen || $retired ? null : NoPermission::WORDS,
            'buildingNetworkEmpty' => ! $retired && $this->buildingNetworkEmpty($piece),
            'releaseOnFile' => $retired ? true : $this->releaseOnFile($piece),
            'plainHttpOn' => $this->plainHttpOn($piece),
            'activity' => $activity,
            'now' => $this->clock->now(),
        ])->render());
    }

    /**
     * Whether the building network's setting reads empty, read only where the piece is offered Set up and
     * the person may read settings.
     *
     * @param  Hardware  $piece  The piece.
     * @return bool False where it is not read, or its read is refused.
     */
    private function buildingNetworkEmpty(Hardware $piece): bool
    {
        if (! HardwareWords::mayBeSetUp($piece) || ! $this->access->mayCall('readSetting')) {
            return false;
        }
        $setting = $this->api->readSetting(self::BUILDING_NETWORK);

        return ! $setting instanceof Refusal && ($setting->value === null || $setting->value === []);
    }

    /**
     * Whether plain HTTP for legacy hardware is on (SEC-68), read only for a legacy piece and a person who
     * may read settings.
     *
     * @param  Hardware  $piece  The piece.
     * @return ?bool Null where it is not read, or its read is refused.
     */
    private function plainHttpOn(Hardware $piece): ?bool
    {
        if (! HardwareWords::plainHttp($piece) || ! $this->access->mayCall('readSetting')) {
            return null;
        }
        $setting = $this->api->readSetting(HardwareWords::PLAIN_HTTP_SETTING);

        return $setting instanceof Refusal ? null : $setting->value === true;
    }

    /**
     * Whether a release of the piece's type is on file, read only where the piece is offered Install update.
     *
     * @param  Hardware  $piece  The piece.
     * @return bool True where it is not read, or its read is refused, so Install update is drawn and the server decides.
     */
    private function releaseOnFile(Hardware $piece): bool
    {
        if (! HardwareWords::mayBeUpdated($piece) || ! $piece->type instanceof HardwareType || ! $this->access->mayCall('listHardwareReleases')) {
            return true;
        }
        $releases = $this->reads->releases($piece->type);

        return $releases instanceof Refusal || $releases !== [];
    }
}
