<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\AgeLine;
use App\ApiClient\ApiPool;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\PlaceAgeLine;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\AreaStewardRoles;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AreaTree;
use App\Support\Admin\HoursInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\PlaceWords;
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
 * `GET /admin/tools/{toolId}` and `GET /admin/areas/{areaId}`: a tool's page and an area's, which is its form
 * (docs/design.md ACC-29, ACC-12, ACC-16, ACC-30, AGE-4, HW-5, ADM-1, D284, D285, D317), under its head; and
 * `GET /admin/tools/new` and `GET /admin/areas/new`, a new one's page, drawn by the same view with no place.
 * Opened from the Tools page or the Areas page, its head steps through that list as it was filtered
 * ({@see Stepping}, with readToolNeighbors or readAreaNeighbors asked once the place is given) and Back leads
 * to the list; opened from another page of the admin screens, Back alone leads there ({@see OpenedFrom});
 * opened any other way, Back alone leads to its list. Every link and form of the page that comes back to it
 * carries where it was opened from, so a press keeps its stepping.
 *
 * Its fields are open and the head's Save sends them ({@see ChangePlace}): in Details its name, a tool's area
 * and its Session and Time limit, an area's Inside and its address; in Access an area's Requirements, the
 * agreements signed and the ID check, the Age rules, a row for each band, and an area's Hours. A tool's area
 * for a person who may not see areas is said in words and no list is read. The agreements a requirement may
 * name are read (listDocuments, `signing`) only where the group is open; where that read is refused the group
 * says so, draws the requirements in words and sends nothing. Every group and Save are drawn disabled with
 * the kit's sentence for a person who may not call the place's change operation; a deleted place has no
 * Save, no More and every field disabled. After the form stand the cards of other records: the
 * certifications it requires, with Add and Remove; an area's areas inside and its tools, each a link to its
 * page; the hardware located there, each a link to its page, with New hardware here; a tool's sessions; and
 * an area's stewards, where the person may see who holds roles: the holdings of roles limited to the area,
 * each with Remove, Add steward, and what each role held there lets a steward do, in the Roles page's words
 * ({@see AreaStewardRoles}); where none is held here, who looks after it from above. An area's Delete is drawn disabled, saying
 * what the person lacks, where moving what is inside asks a permission they do not hold (ACC-29, PRM-7).
 *
 * A new one's page has the head with Back alone to the list, Create, no More and no Discard, with an
 * idempotency key, so a second press adds nothing more ({@see SavePlace}). It asks what the page asks: its
 * Details; Access, each of the organization's age bands at Alone, and for an area its Requirements, none, and
 * its Hours, every hour; and the certifications it requires, as a line of pills, for an area a second line
 * of those it marks as required. Access and the certifications are drawn disabled with the kit's sentence
 * where the person may not change one, since Create sets them once it is made. Its areas inside, tools,
 * hardware, sessions and stewards wait until it exists.
 */
final readonly class ShowPlace
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'placeForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'placeHead';

    /**
     * The parts Save, Discard and every act in More redraw (public/assets/parts.js): the head, with its name,
     * its status and its acts, and everything under it, the form among it, drawn again from the place as it
     * stands with its new version tag; where the form holds changes not saved, the page asks first.
     */
    public const string WHOLE = self::HEAD.' placeBody';

    /**
     * The parts the Requires card's Add and Remove redraw: the card, and the head, whose acts carry the
     * place's version tag, which each changes. The page renews (<x-record-head renews>), so the open form
     * takes the new tag and what was typed stays.
     */
    public const string REQUIRES = self::HEAD.' placeRequires';

    /** The Stewards card, which its Add and Remove redraw. */
    public const string STEWARDS = 'placeStewards';

    /** How many agreements are offered: the largest page the API gives. */
    private const int AGREEMENTS_READ = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Places  $places  The tools and areas.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  RefusalsForPeople  $refusals  A refused list of agreements as the group shows it.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  ToolSessions  $sessions  A tool's Sessions card.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     * @param  AreaStewardRoles  $stewardRoles  An area's stewards as holdings of roles limited to it.
     * @param  OrganizationTime  $organization  The organization's age bands, which a new one's Age rules draws.
     */
    public function __construct(
        private ApiPool $pool,
        private Places $places,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private AdminFeedback $feedback,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private Stepping $stepping,
        private ClockInterface $clock,
        private ToolSessions $sessions,
        private UrlGenerator $urls,
        private Factory $views,
        private AreaStewardRoles $stewardRoles,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $type = PlaceType::of($request);
        $placeId = PlaceType::id($request);
        $routes = PlaceWords::routes($type);
        $list = $this->urls->route($routes.'index');
        if ($placeId === null) {
            return $this->newPage($request, $type, Steps::backAlone($list, PlaceWords::plural($type)));
        }
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, Places::operation('read', $type), PlaceWords::noun($type));
        }
        $area = $type === HardwareLocationType::Area;
        $fieldsOpen = ! $place->retired && $this->access->mayCall(Places::operation('change', $type));
        // Once the place is given, what its page draws is asked together: the areas (a tool's page for a
        // person who may not see areas draws its area in words, so it reads no list), the stewards and
        // the agreements an area's requirements may name.
        $askedAreas = ! $area && ! $this->access->mayCall('listAreas') ? null : Places::askAreas($this->pool);
        $askedSessions = $area ? null : $this->sessions->ask($place->id, $request);
        $askedStewards = $area && $this->access->mayCall('listPermissionHolders') ? $this->places->askStewards() : null;
        if ($area) {
            $this->stewardRoles->ask();
        }
        $askedAgreements = $area && $fieldsOpen && $place->areaRequirements !== null ? $this->pool->listDocuments(signing: true, limit: self::AGREEMENTS_READ) : null;
        $areas = $askedAreas === null ? null : $this->places->allFrom(HardwareLocationType::Area, $askedAreas->answer());
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $place->name);
        }
        $tree = $areas === null ? null : AreaTree::of($areas);
        $tools = [];
        $stewards = null;
        $stewardRoles = null;
        if ($area) {
            $stewardRoles = $this->stewardRoles->of($place->id);
            if ($stewardRoles instanceof Refusal) {
                return $this->pages->refusedPage($stewardRoles, 'listRoleGrants', $place->name);
            }
            $tools = $this->access->mayCall('listTools') ? $this->places->toolsIn($place->id) : [];
            if ($tools instanceof Refusal) {
                return $this->pages->refusedPage($tools, 'listTools', $place->name);
            }
            if ($askedStewards !== null) {
                $stewards = $this->places->stewards($askedStewards);
                if ($stewards instanceof Refusal) {
                    return $this->pages->refusedPage($stewards, 'listPermissionHolders', $place->name);
                }
            }
        }
        $sessions = $area ? null : $this->sessions->of($place->id, $request, $askedSessions);
        if ($sessions instanceof RedirectResponse) {
            return $sessions;
        }
        $agreements = [];
        $agreementsRefused = null;
        if ($askedAgreements !== null) {
            $read = $askedAgreements->answer();
            if ($read instanceof Refusal) {
                $agreementsRefused = $this->refusals->forPerson($read, 'listDocuments');
            } else {
                $agreements = $read->items;
            }
        }
        $own = ChangePlace::ownRequirements($place);
        $kept = RecordTags::keptFromSending($request, SavePlace::FORM);
        $drawn = static fn (string $field, string $read): string => $kept && is_string($request->old($field)) ? $request->old($field) : $read;
        $areaTools = array_values(array_filter($tools, static fn (PlaceShown $tool): bool => $tool->area?->id === $place->id));

        return new Response($this->views->make('admin.places.show', [
            'type' => $type,
            'place' => $place,
            // The neighbors are read once the place is given, and only where its list opened it.
            'steps' => ($area
                ? $this->stepping->steps($request, AreaList::ROUTE, AreaList::OPERATION, $placeId, $routes.'show', 'placeId')
                : $this->stepping->steps($request, ToolList::ROUTE, ToolList::OPERATION, $placeId, $routes.'show', 'placeId'))
                ?? OpenedFrom::backAlone($request, $list, PlaceWords::plural($type)),
            'kept' => OpenedFrom::kept($request),
            'areas' => $tree?->choicesFor($area ? $placeId : null)->rows,
            'idempotencyKey' => null,
            'etag' => RecordTags::forForm($request, SavePlace::FORM, $place->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'fieldsOpen' => $fieldsOpen,
            'saveWhyOff' => $fieldsOpen || $place->retired ? null : NoPermission::WORDS,
            'drawnFacts' => $drawn(ChangePlace::DRAWN_DETAILS, ChangePlace::getDetails($place, $type)),
            'drawnAgeLines' => $place->ageLines === null ? null : $drawn(ChangePlace::DRAWN_AGE_LINES, ChangePlace::ageLinesDrawn($place)),
            'drawnHours' => $place->hours === null ? null : $drawn(ChangePlace::DRAWN_HOURS, HoursInput::drawn($place->hours)),
            'drawnRequirements' => ! $area || $place->areaRequirements === null || $agreementsRefused !== null ? null : $drawn(ChangePlace::DRAWN_REQUIREMENTS, ChangePlace::requirementsDrawn($place)),
            'ownRequirements' => $own,
            'agreements' => RequirementRows::choices($agreements, $own),
            'agreementsRefused' => $agreementsRefused,
            'inside' => $tree === null || ! $area ? [] : array_values(array_filter(array_column($tree->rows, 'area'), static fn (PlaceShown $one): bool => $one->area?->id === $place->id)),
            'areaTools' => $areaTools,
            'retireWords' => $area && $this->access->mayCall('retireArea') ? PlaceWords::retireLacking(array_filter($areaTools, static fn (PlaceShown $tool): bool => ! $tool->retired) !== [], ($place->hardware ?? []) !== [], $this->access->mayCall('changeTool'), $this->access->mayCall('setHardwareLocation')) : null,
            'tree' => $tree,
            'stewards' => $stewards?->of($place, $tree ?? AreaTree::of([])),
            'stewardRoles' => $stewardRoles,
            'now' => $this->clock->now(),
            'sessions' => $sessions,
        ])->render());
    }

    /**
     * A new tool's page or a new area's: its Details alone, with the areas to choose from, Back alone to the
     * list, and an idempotency key.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  Steps  $steps  Back alone, to the list.
     */
    private function newPage(Request $request, HardwareLocationType $type, Steps $steps): Response
    {
        $title = 'New '.strtolower(PlaceWords::noun($type));
        $areas = $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', $title);
        }
        $createOpen = $this->access->mayCall(Places::operation('create', $type));
        $area = $type === HardwareLocationType::Area;
        // The Access group and its certifications are set once it is made, by the calls a change makes.
        $accessOpen = $createOpen && $this->access->mayCall(Places::operation('change', $type));
        $agreements = [];
        $agreementsRefused = null;
        if ($area && $accessOpen) {
            $read = $this->pool->listDocuments(signing: true, limit: self::AGREEMENTS_READ)->answer();
            if ($read instanceof Refusal) {
                $agreementsRefused = $this->refusals->forPerson($read, 'listDocuments');
            } else {
                $agreements = $read->items;
            }
        }
        $ageLines = self::newAgeLines($this->organization->organization()->ageBands ?? [0]);
        $lines = [];
        foreach ($ageLines as $band) {
            $lines[$band->fromAge] = AgeLine::Alone->value;
        }

        return new Response($this->views->make('admin.places.show', [
            'type' => $type,
            'place' => null,
            'steps' => $steps,
            'kept' => [],
            'areas' => AreaTree::of($areas)->choicesFor(null)->rows,
            'idempotencyKey' => $this->keys->forForm($request, SavePlace::FORM),
            'etag' => null,
            'othersSaved' => null,
            'fieldsOpen' => $createOpen,
            'accessOpen' => $accessOpen,
            'saveWhyOff' => $createOpen ? null : NoPermission::WORDS,
            'drawnFacts' => null,
            'ageLines' => $ageLines,
            'drawnAgeLines' => ChangePlace::ageLinesSignature($lines),
            'drawnHours' => $area ? HoursInput::drawn([]) : null,
            'drawnRequirements' => $area && $agreementsRefused === null ? json_encode([], JSON_THROW_ON_ERROR) : null,
            'ownRequirements' => [],
            'agreements' => RequirementRows::choices($agreements, []),
            'agreementsRefused' => $agreementsRefused,
            'certificationsWhyOff' => $accessOpen && $this->access->mayCall(PlaceRequirements::operation($type)) && $this->access->mayCall('listCertifications') ? null : NoPermission::WORDS,
        ])->render());
    }

    /**
     * A new place's line for each of the organization's age bands, each alone, as a place given no line reads.
     *
     * @param  list<int>  $bands  The age each band starts at, youngest first.
     * @return list<PlaceAgeLine>
     */
    private static function newAgeLines(array $bands): array
    {
        $lines = [];
        foreach ($bands as $place => $fromAge) {
            $next = $bands[$place + 1] ?? null;
            $lines[] = new PlaceAgeLine($fromAge, $next === null ? null : $next - 1, AgeLine::Alone, AgeLine::Alone, null);
        }

        return $lines;
    }
}
