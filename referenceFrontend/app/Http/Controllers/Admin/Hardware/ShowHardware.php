<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HardwareReleaseList;
use App\ApiClient\HardwareState;
use App\ApiClient\HardwareType;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\HardwareSettingFields;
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
 * `GET /admin/hardware/{hardwareId}`: a piece of hardware's page, which is its form, under its head, with its
 * acts in More and the card Recent activity (HW-5, HW-9, HW-15, HW-16, HW-17, ACC-24, INT-14, ADM-1, ADM-16,
 * SEC-68).
 *
 * Opened from the Hardware page, its head steps through that list; opened from another page of the admin
 * screens, Back alone leads there; opened any other way, Back alone leads to the Hardware page, and every link
 * and form that comes back to it keeps the page it was opened from. Every field is drawn disabled with the kit's
 * sentence for a person who may not change hardware, and the location also for one who may not set it or list
 * the tools and the areas, whose lists are then not read; a retired piece has no form. Each act in More is
 * drawn disabled with its words where the person may not make its call, Set up also while the building
 * network's setting is empty, read only where Set up is offered and the person may read settings, and Install
 * update while no release of the piece's type is on file. A legacy piece carries a red status, Plain HTTP, for
 * everyone who sees it, with the words that its calls are refused where the setting was read and is off, and
 * its type draws no screen. A hardware setting's select offers each other piece that holds a lock as the
 * Unlock form names it, one that cannot be unlocked now drawn disabled unless it is the value set. Each press
 * that moves the piece's version tag redraws the head and the form's part, so the page asks first where the
 * form holds a change.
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
     * The parts Save, Discard and every act in More redraw (public/assets/parts.js): the head, whose title, line,
     * facts and More they change, and the part that holds the form, drawn again from the piece as it stands
     * with its new version tag; where it holds changes not saved, the page asks first.
     */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** The name Set up, Replace key and Delete carry as a form, so their refusal is said on the page. */
    public const string ACT_FORM = 'hardwareAct';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Hardware';

    /** What Install update says, drawn disabled, where no release of the piece's type is on file. */
    public const string UPLOAD_FIRST = 'Upload a release first';

    /** What Set up says, drawn disabled, to a person who may not make API keys. */
    public const string MAKE_KEYS_NOT_GRANTED = "Your roles don't let you make API keys";

    /** What Replace key and Revoke key say, drawn disabled, to a person who may not manage API keys. */
    public const string MANAGE_KEYS_NOT_GRANTED = "Your roles don't let you manage API keys";

    /** What Set up says, drawn disabled, while the building network's setting is empty. */
    public const string NO_BUILDING_NETWORK = 'Set the building network first';

    /** The setting that lists the building network's ranges. */
    public const string BUILDING_NETWORK = 'buildingNetworkRanges';

    /**
     * @param  Places  $places  The tools and areas to choose from.
     * @param  HardwareReads  $reads  The releases of the piece's type, and the hardware a hardware setting may name.
     * @param  HardwareActivity  $activity  The card Recent activity, of a piece whose type asks the access check.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  CurrentPerson  $access  Whether the person may manage hardware, see the places it goes to, and read settings.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  ClockInterface  $clock  Now, for how long ago the piece was last seen.
     * @param  UrlGenerator  $urls  The Hardware page, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private Places $places,
        private HardwareReads $reads,
        private HardwareActivity $activity,
        private AdminResponses $pages,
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
        $this->access->token();
        $piece = $this->pool->readHardware($hardwareId)->answer();
        if ($piece instanceof Refusal) {
            return $this->pages->refusedPage($piece, 'readHardware', self::BACK_TO);
        }
        $retired = $piece->state === HardwareState::Retired;
        $placing = ! $retired && $this->access->mayCall('setHardwareLocation') && ChangeHardware::mayPlace($this->access);
        $askedTools = $placing ? Places::askAll($this->pool, HardwareLocationType::Tool) : null;
        $askedAreas = $placing ? Places::askAll($this->pool, HardwareLocationType::Area) : null;
        $askedNetwork = ! $retired && HardwareWords::mayBeSetUp($piece) && $this->access->mayCall('readSetting') ? $this->pool->readSetting(self::BUILDING_NETWORK) : null;
        $askedPlainHttp = HardwareWords::plainHttp($piece) && $this->access->mayCall('readSetting') ? $this->pool->readSetting(HardwareWords::PLAIN_HTTP_SETTING) : null;
        $askedPieces = ! $retired && HardwareSettingFields::namesHardware($piece) ? $this->reads->askHardware() : null;
        $askedReleases = HardwareWords::mayBeUpdated($piece) && $piece->type instanceof HardwareType && $this->access->mayCall('listHardwareReleases') ? $this->reads->askReleases($piece->type) : null;
        $activity = $this->activity->of($piece, $request);
        if ($activity instanceof RedirectResponse) {
            return $activity;
        }
        $places = null;
        if ($askedTools !== null && $askedAreas !== null) {
            $choices = [];
            foreach ([HardwareLocationType::Tool, HardwareLocationType::Area] as $type) {
                $read = $this->places->allFrom($type, ($type === HardwareLocationType::Tool ? $askedTools : $askedAreas)->answer());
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
        $pieces = $askedPieces === null ? null : $this->reads->hardware($askedPieces);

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
            'hardwareChoices' => $pieces === null || $pieces instanceof Refusal ? [] : HardwareSettingFields::hardwareChoices($pieces['items'], $piece->id),
            'saveWhyOff' => $fieldsOpen || $retired ? null : NoPermission::WORDS,
            'buildingNetworkEmpty' => self::buildingNetworkEmpty($askedNetwork),
            'releaseOnFile' => $retired || $askedReleases === null || $this->releaseOnFile($piece, $askedReleases),
            'plainHttpOn' => self::plainHttpOn($askedPlainHttp),
            'activity' => $activity,
            'now' => $this->clock->now(),
        ])->render());
    }

    /**
     * Whether the building network's setting reads empty, asked only where the piece, not retired, is
     * offered Set up and the person may read settings.
     *
     * @param  ?PendingCall<Setting>  $asked  The setting, asked; null for one not asked.
     * @return bool False where it is not read, or its read is refused.
     */
    private static function buildingNetworkEmpty(?PendingCall $asked): bool
    {
        $setting = $asked?->answer();

        return $setting !== null && ! $setting instanceof Refusal && ($setting->value === null || $setting->value === []);
    }

    /**
     * Whether plain HTTP for legacy hardware is on (SEC-68), asked only for a legacy piece and a person who
     * may read settings.
     *
     * @param  ?PendingCall<Setting>  $asked  The setting, asked; null for one not asked.
     * @return ?bool Null where it is not read, or its read is refused.
     */
    private static function plainHttpOn(?PendingCall $asked): ?bool
    {
        $setting = $asked?->answer();

        return $setting === null || $setting instanceof Refusal ? null : $setting->value === true;
    }

    /**
     * Whether a release of the piece's type is on file, read only where the piece is offered Install update.
     *
     * @param  Hardware  $piece  The piece, of a known type.
     * @param  PendingCall<HardwareReleaseList>  $asked  The first page of its type's releases, asked.
     * @return bool True where its read is refused, so Install update is drawn and the server decides.
     */
    private function releaseOnFile(Hardware $piece, PendingCall $asked): bool
    {
        $releases = $piece->type instanceof HardwareType ? $this->reads->releases($piece->type, $asked) : [];

        return $releases instanceof Refusal || $releases !== [];
    }
}
