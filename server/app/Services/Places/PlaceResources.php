<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Access\PlaceRequirement;
use App\Http\Resources\Areas\AccessArea;
use App\Http\Resources\Areas\AreaHoursAbove;
use App\Http\Resources\Areas\AreaRequirement as AreaRequirementResource;
use App\Http\Resources\Areas\PlaceAgeLine;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Hardware\Hardware as HardwareResource;
use App\Http\Resources\Hours\HoursPeriod;
use App\Http\Resources\Reference;
use App\Http\Resources\Tools\Tool as ToolResource;
use App\Http\Resources\Tools\ToolYours;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Requirements\Requirement;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Access\PlaceRequirements;
use App\Services\Access\ToolSessions;
use App\Services\Areas\AreaHours;
use App\Services\Areas\AreaRequirements;
use App\Services\Documents\DocumentVersions;
use App\Services\Hardware\HardwareResources;
use App\Services\Requirements\Requirements;
use App\Support\Access\AccessQuestion;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use App\Support\Areas\AreaRequirement;
use Illuminate\Database\Eloquent\Collection;
use Psr\Clock\ClockInterface;

/**
 * The answers for tools and areas (ACC-29, ACC-12, API-25): the one place a tool's or an area's answer is put
 * together, each fact read once for all the records of an answer.
 *
 * A page of them costs the same few statements as one, and an area four levels deep the same as one at the
 * top. What an area takes from above, its address and a mark, is read from the areas above it, read in one
 * statement for the whole page. A read carries the hardware located at the record, each piece whole as its
 * own read gives it, by name, eight at most, the most that may be located there (HW-5), and retired pieces
 * left out. It is given only to a caller who may see hardware at that record, and is left out for anyone
 * else. A row of a list never carries it. A read also carries what the record requires
 * ({@see PlaceRequirements}), and a tool's read what the tool is to the caller now, as the one decider answers
 * for them at it with no credential named, so a member sees what it would take to use it (CERT-10, P5), a
 * tool another person holds now asked about as in use. A caller who is no person is given no such answer.
 * Whether a tool is in use, which names nobody, is read for every tool of an answer in one statement (ACC-9).
 * A read carries the line in force for every age band too, as the access decision reads it
 * ({@see AccessAgeLines}), so the screen and the decision read one thing (AGE-4). An area's read carries its
 * weekly hours and those of each area above it that has some, the nearest first, read for the whole chain in
 * one statement (ACC-16). An area's read and a tool's carry what a person must have to be there (ACC-30): an
 * area's own list and each area's above; a tool's, which lists none, its area's and each area's above, or for
 * a tool in no area what the areas at the top list.
 */
final readonly class PlaceResources
{
    /** The most pieces of hardware located at one tool or one area (HW-5). */
    public const int MOST_HARDWARE = 8;

    /**
     * @param  HardwareResources  $hardware  The answer for each piece located there.
     * @param  Authorizer  $permissions  Whether the caller may see the hardware there.
     * @param  PlaceRequirements  $requirements  What a tool or an area requires.
     * @param  AccessDecision  $decision  What a tool is to the caller.
     * @param  PersonRepository  $people  The person a caller stands for.
     * @param  ClockInterface  $clock  The moment the caller is answered for.
     * @param  AccessAgeLines  $ageLines  The line in force for every band at a tool or an area.
     * @param  ToolSessions  $sessions  Who holds each tool now.
     * @param  AreaHours  $hours  The weekly hours of an area and of each area above it.
     * @param  AreaRequirements  $areaRequirements  What an area and each area above it list.
     * @param  Requirements  $lists  The agreements an area's list names.
     * @param  DocumentVersions  $versions  The version each of those agreements stands at.
     */
    public function __construct(
        private HardwareResources $hardware,
        private Authorizer $permissions,
        private PlaceRequirements $requirements,
        private AccessDecision $decision,
        private PersonRepository $people,
        private ClockInterface $clock,
        private AccessAgeLines $ageLines,
        private ToolSessions $sessions,
        private AreaHours $hours,
        private AreaRequirements $areaRequirements,
        private Requirements $lists,
        private DocumentVersions $versions,
    ) {}

    /**
     * The read of one tool, with the hardware located at it where the caller may see it.
     *
     * @param  Tool  $tool  The tool, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function tool(Tool $tool, Caller $caller): ToolResource
    {
        $chain = $this->toolChains([$tool])[$tool->id];
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $holder = $this->sessions->holders([$tool->id], $now)[$tool->id] ?? null;
        $person = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $yours = $person === null ? null : ToolYours::of($this->decision->decide(AccessQuestion::atPlace($person, $now, $tool, $chain, $holder)));

        return ToolResource::of($tool, $chain, $holder !== null, $this->located($caller, $tool, 'tool_id'), PlaceRequirement::list($this->requirements->ofTool($tool, $chain)), $yours, PlaceAgeLine::list($this->ageLines->listLines($tool, $chain)));
    }

    /**
     * What a person must have to use a tool, as listToolRequirements lists it ({@see listed()}): what its area
     * lists, then each area above, the nearest first; for a tool in no area, what every area at the top that is not
     * retired lists. Its chain in two statements, then four at most.
     *
     * @param  Tool  $tool  The tool, saved.
     * @return list<AreaRequirementResource>
     */
    public function toolRequirements(Tool $tool): array
    {
        return $this->listed($this->toolChains([$tool])[$tool->id], null);
    }

    /**
     * The rows of some tools, in their order.
     *
     * @param  list<Tool>  $tools  The tools, saved.
     * @return list<ToolResource>
     */
    public function toolRows(array $tools): array
    {
        $chains = $this->toolChains($tools);
        $holders = $this->sessions->holders(array_map(static fn (Tool $tool): int => $tool->id, $tools), $this->clock->now());

        return array_map(static fn (Tool $tool): ToolResource => ToolResource::of($tool, $chains[$tool->id], isset($holders[$tool->id]), null), $tools);
    }

    /**
     * The read of one area, with the hardware located at it where the caller may see it.
     *
     * @param  Area  $area  The area, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function area(Area $area, Caller $caller): AccessArea
    {
        $chain = AreaChain::of($area, Area::above([$area]));
        $area->knowChain($chain);

        $hours = $this->hours->ofAreas(array_map(static fn (Area $each): int => $each->id, $chain->areas));
        $above = [];
        foreach (array_slice($chain->areas, 1) as $each) {
            if (isset($hours[$each->id])) {
                $above[] = new AreaHoursAbove(Reference::of($each), HoursPeriod::list($hours[$each->id]));
            }
        }

        return AccessArea::of($chain, $this->located($caller, $area, 'area_id'), PlaceRequirement::list($this->requirements->ofArea($chain)), $this->listed($chain, $area->id), PlaceAgeLine::list($this->ageLines->listLines($area, $chain)), HoursPeriod::list($hours[$area->id] ?? null), $above);
    }

    /**
     * What a person must have to be in a place, as its read shows it: what each area of its chain lists, the
     * nearest first, or for a place in no area what every area at the top that is not retired lists, by the
     * area's row key; each agreement and the ID check once, each agreement at the version it stands at. The
     * rows are read as the access decision reads them ({@see AreaRequirements}), so a page and a door never
     * disagree. Four statements at most ({@see listedOfEach()}).
     *
     * @param  AreaChain  $chain  The place's area and every area above it, nearest first; empty for a place in no area.
     * @param  ?int  $own  The row key of the area whose own rows name no area (`from` null): the area read; null for a tool, whose every row names one.
     * @return list<AreaRequirementResource>
     */
    private function listed(AreaChain $chain, ?int $own): array
    {
        return $this->listedOfEach([$chain], [$own])[0];
    }

    /**
     * What a person must have to be in each of some places, as {@see listed()} gives it for one, read for them
     * all at once, so a page of areas carries it on each row: four statements at most, whatever the number of
     * places: the lists, the agreements, their versions, and the areas the lists name that no chain holds.
     *
     * @param  list<AreaChain>  $chains  Each place's chain, nearest first.
     * @param  list<?int>  $owns  For each, in the same order, the row key of the area whose own rows name no area.
     * @return list<list<AreaRequirementResource>> In the order of the chains.
     */
    private function listedOfEach(array $chains, array $owns): array
    {
        $listedOfEach = $this->areaRequirements->ofChains($chains);
        $all = [];
        foreach ($chains as $index => $chain) {
            foreach ($listedOfEach[$index] ?? [] as $each) {
                $all[] = $each;
            }
        }
        $agreements = $this->lists->agreementsOf(array_map(static fn (AreaRequirement $each): Requirement => $each->requirement, $all));
        $current = $this->versions->currentOf(array_values($agreements));
        $byKey = [];
        foreach ($chains as $chain) {
            foreach ($chain->areas as $each) {
                $byKey[$each->id] = $each;
            }
        }
        $missing = array_values(array_unique(array_filter(array_map(static fn (AreaRequirement $each): int => $each->areaKey, $all), static fn (int $key): bool => ! isset($byKey[$key]))));
        if ($missing !== []) {
            foreach (Area::query()->whereIn('id', $missing)->get()->all() as $each) {
                $byKey[$each->id] = $each;
            }
        }
        $answers = [];
        foreach ($chains as $index => $chain) {
            $own = $owns[$index] ?? null;
            $answers[] = array_map(static function (AreaRequirement $each) use ($agreements, $current, $byKey, $own): AreaRequirementResource {
                $agreement = $each->requirement->document_id === null ? null : $agreements[$each->requirement->document_id];

                return new AreaRequirementResource(
                    $each->requirement->type,
                    // A requirement names an agreement, never a link, so there is no address to give.
                    $agreement === null ? null : DocumentSummary::of($agreement, $current[$agreement->id], false),
                    $each->areaKey === $own ? null : Reference::ofAny($byKey[$each->areaKey] ?? null),
                );
            }, $listedOfEach[$index] ?? []);
        }

        return $answers;
    }

    /**
     * The rows of some areas, in their order, each with what a person must have to be in it, read for the page
     * at once.
     *
     * @param  list<Area>  $areas  The areas, saved.
     * @return list<AccessArea>
     */
    public function areaRows(array $areas): array
    {
        $above = Area::above($areas);
        $chains = array_map(static fn (Area $area): AreaChain => AreaChain::of($area, $above), $areas);
        $listed = $areas === [] ? [] : $this->listedOfEach($chains, array_map(static fn (Area $area): int => $area->id, $areas));

        return array_map(static fn (Area $area, AreaChain $chain, array $requirements): AccessArea => AccessArea::of($chain, null, requirements: $requirements), $areas, $chains, $listed);
    }

    /**
     * The chain of each tool's area, read in two statements for them all, and kept on each tool.
     *
     * @param  list<Tool>  $tools  The tools, saved.
     * @return array<int, AreaChain> By the tool's row key; empty for a tool in no area.
     */
    private function toolChains(array $tools): array
    {
        (new Collection($tools))->load(['area']);
        $areas = [];
        foreach ($tools as $tool) {
            if ($tool->area_id !== null && $tool->area !== null) {
                $areas[] = $tool->area;
            }
        }
        $above = Area::above($areas);
        $chains = [];
        foreach ($tools as $tool) {
            $chains[$tool->id] = $tool->area_id !== null && $tool->area !== null ? AreaChain::of($tool->area, $above) : new AreaChain([]);
            if ($chains[$tool->id]->areas !== []) {
                $tool->knowChain($chains[$tool->id]);
            }
        }

        return $chains;
    }

    /**
     * The hardware located at a record, not retired, by name; null where the caller may not see
     * hardware there.
     *
     * @param  Caller  $caller  Who is asking.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  string  $column  The hardware's column that names it.
     * @return ?list<HardwareResource>
     */
    private function located(Caller $caller, Tool|Area $place, string $column): ?array
    {
        if ($this->permissions->checkRecord($caller, Permission::AccessHardwareView, $place) !== true) {
            return null;
        }
        $pieces = Hardware::query()->where($column, $place->id)->whereNull('retired_at')->orderBy('name')->orderBy('id')->limit(self::MOST_HARDWARE)->get()->all();

        return $this->hardware->of(array_values($pieces), $caller);
    }
}
