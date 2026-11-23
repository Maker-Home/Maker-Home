<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Access\PlaceRequirement;
use App\Http\Resources\Areas\AccessArea;
use App\Http\Resources\Areas\AreaHoursAbove;
use App\Http\Resources\Areas\AreaRequirement as AreaRequirementAnswer;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Areas\PlaceAgeLine;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Hardware\Hardware as HardwareAnswer;
use App\Http\Resources\Hours\HoursPeriod;
use App\Http\Resources\Tools\Tool as ToolAnswer;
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
use App\Services\Hardware\HardwareAnswers;
use App\Services\Requirements\Requirements;
use App\Support\Access\AccessQuestion;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use App\Support\Areas\AreaRequirement;
use Illuminate\Database\Eloquent\Collection;
use Psr\Clock\ClockInterface;

/**
 * The answers for tools and areas (docs/design.md ACC-29, ACC-12, R585, D285): the one place a tool's or
 * an area's answer is put together, each fact read once for all the records of an answer, so a page of
 * them costs the same few statements as one, and an area four levels deep the same as one at the top.
 * What an area takes from above, its address and a mark, is read from the areas above it, read in one
 * statement for the whole page.
 *
 * A read carries the hardware located at the record, each piece whole as its own read gives it, by name,
 * the most {@see MOST_HARDWARE} that may be located there, and retired pieces left out. It is given only
 * to a caller who may see hardware at that record, and is left out for anyone else. A row of a list never
 * carries it.
 *
 * A read also carries what the record requires ({@see PlaceRequirements}), and a tool's read what the
 * tool is to the caller now, as the one decider answers for them at it with no credential named, so a
 * member sees what it would take to use it (CERT-10, P5), a tool another person holds now asked about as
 * in use. A caller who is no person is given no such answer. Whether a tool is in use, which names nobody,
 * is read for every tool of an answer in one statement (ACC-9). A read carries the line in force for every age band too, as the access decision reads it
 * ({@see AccessAgeLines}), so the screen and the decision read one thing (AGE-4). An area's read carries its
 * weekly hours and those of each area above it that has some, the nearest first, read for the whole chain in
 * one statement (ACC-16), and what a person must have to be in it, its own list and each area's above (ACC-30).
 */
final readonly class PlaceAnswers
{
    /** The most pieces of hardware located at one tool or one area (R605). */
    public const int MOST_HARDWARE = 8;

    /**
     * @param  HardwareAnswers  $hardware  The answer for each piece located there.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the hardware there.
     * @param  PlaceRequirements  $requirements  What a tool or an area requires.
     * @param  AccessDecision  $decision  What a tool is to the caller.
     * @param  PersonRecords  $people  The person a caller stands for.
     * @param  ClockInterface  $clock  The moment the caller is answered for.
     * @param  AccessAgeLines  $ageLines  The line in force for every band at a tool or an area.
     * @param  ToolSessions  $sessions  Who holds each tool now.
     * @param  AreaHours  $hours  The weekly hours of an area and of each area above it.
     * @param  AreaRequirements  $areaRequirements  What an area and each area above it list.
     * @param  Requirements  $lists  The agreements an area's list names.
     * @param  DocumentVersions  $versions  The version each of those agreements stands at.
     */
    public function __construct(
        private HardwareAnswers $hardware,
        private PermissionAnswer $permissions,
        private PlaceRequirements $requirements,
        private AccessDecision $decision,
        private PersonRecords $people,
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
    public function tool(Tool $tool, Caller $caller): ToolAnswer
    {
        $chain = $this->toolChains([$tool])[$tool->id];
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $holder = $this->sessions->holders([$tool->id], $now)[$tool->id] ?? null;
        $person = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $yours = $person === null ? null : ToolYours::of($this->decision->decide(AccessQuestion::atPlace($person, $now, $tool, $chain, $holder)));

        return ToolAnswer::of($tool, $chain, $holder !== null, $this->located($caller, $tool, 'tool_id'), PlaceRequirement::list($this->requirements->ofTool($tool, $chain)), $yours, PlaceAgeLine::list($this->ageLines->inForceAt($tool, $chain)));
    }

    /**
     * The rows of some tools, in their order.
     *
     * @param  list<Tool>  $tools  The tools, saved.
     * @return list<ToolAnswer>
     */
    public function toolRows(array $tools): array
    {
        $chains = $this->toolChains($tools);
        $holders = $this->sessions->holders(array_map(static fn (Tool $tool): int => $tool->id, $tools), $this->clock->now());

        return array_map(static fn (Tool $tool): ToolAnswer => ToolAnswer::of($tool, $chains[$tool->id], isset($holders[$tool->id]), null), $tools);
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
                $above[] = new AreaHoursAbove(new AreaSummary($each->publicId(), $each->name), HoursPeriod::list($hours[$each->id]));
            }
        }

        return AccessArea::of($chain, $this->located($caller, $area, 'area_id'), PlaceRequirement::list($this->requirements->ofArea($chain)), $this->listed($chain), PlaceAgeLine::list($this->ageLines->inForceAt($area, $chain)), HoursPeriod::list($hours[$area->id] ?? null), $above);
    }

    /**
     * What a person must have to be in an area, as its read shows it: its own, in order, then what each area
     * above lists, the nearest first, each agreement and the ID check once, each agreement at the version it
     * stands at. Three statements at most: the lists, the agreements and their versions.
     *
     * @param  AreaChain  $chain  The area and every area above it, the area first.
     * @return list<AreaRequirementAnswer>
     */
    private function listed(AreaChain $chain): array
    {
        $listed = $this->areaRequirements->ofChains([$chain])[0] ?? [];
        $agreements = $this->lists->agreementsOf(array_map(static fn (AreaRequirement $each): Requirement => $each->requirement, $listed));
        $current = $this->versions->currentOf(array_values($agreements));
        $byKey = [];
        foreach ($chain->areas as $each) {
            $byKey[$each->id] = $each;
        }
        $own = $chain->areas[0]->id ?? null;

        return array_map(static function (AreaRequirement $each) use ($agreements, $current, $byKey, $own): AreaRequirementAnswer {
            $agreement = $each->requirement->document_id === null ? null : $agreements[$each->requirement->document_id];

            return new AreaRequirementAnswer(
                $each->requirement->type,
                // A requirement names an agreement, never a link, so there is no address to give.
                $agreement === null ? null : DocumentSummary::of($agreement, $current[$agreement->id], false),
                $each->areaKey === $own ? null : AreaSummary::of($byKey[$each->areaKey] ?? null),
            );
        }, $listed);
    }

    /**
     * The rows of some areas, in their order.
     *
     * @param  list<Area>  $areas  The areas, saved.
     * @return list<AccessArea>
     */
    public function areaRows(array $areas): array
    {
        $above = Area::above($areas);

        return array_map(static fn (Area $area): AccessArea => AccessArea::of(AreaChain::of($area, $above), null), $areas);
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
     * @return ?list<HardwareAnswer>
     */
    private function located(Caller $caller, Tool|Area $place, string $column): ?array
    {
        if ($this->permissions->forRecord($caller, Permission::AccessHardwareView, $place) !== true) {
            return null;
        }
        $pieces = Hardware::query()->where($column, $place->id)->whereNull('retired_at')->orderBy('name')->orderBy('id')->limit(self::MOST_HARDWARE)->get()->all();

        return $this->hardware->of(array_values($pieces), $caller);
    }
}
