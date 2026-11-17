<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Events\EventAccess as EventAccessAnswer;
use App\Http\Resources\Events\EventAccessTool;
use App\Http\Resources\Tools\ToolSummary;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Places\NamedPlaces;
use App\Support\Api\Caller;
use App\Support\EventGround\EventAccess;
use App\Support\EventGround\EventAccessInput;
use App\Support\Refusal;

/**
 * The places an event's or a course's access names (docs/design.md EVT-34, SEC-10, PRM-5): each area and
 * tool sent is found, not retired, and in the caller's reach by `access.area.view`: an area itself, and a
 * tool by its area, or for a tool in no area for every record. What a class opens is named by someone with
 * a say over the place, so `access.tool.view`, which every member in good standing holds, reaches no tool
 * here. One that does not exist, is retired or is not the caller's to see is
 * answered alike, `unknownReference`, so nobody learns of a place outside their reach. And the answer of a
 * stored arrangement, each place by its summary, by name.
 */
final readonly class EventAccessPlaces
{
    /**
     * @param  NamedPlaces  $places  Finds each place and asks whether the caller reaches it.
     */
    public function __construct(
        private NamedPlaces $places,
    ) {}

    /**
     * The arrangement an input names, each place found and reached.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  EventAccessInput  $input  The arrangement as sent.
     * @param  string  $prefix  What comes before the input's own fields in the body, as `access.`; empty where it is the body.
     * @return EventAccess|Refusal A refusal with code `unknownReference` naming the field of an area or a
     *                             tool not found or not the caller's to see.
     */
    public function resolve(Caller $caller, EventAccessInput $input, string $prefix): EventAccess|Refusal
    {
        $areaKeys = [];
        foreach ($input->areaIds as $index => $areaId) {
            $area = $this->places->area($caller, Permission::AccessAreaView, $areaId, "{$prefix}areaIds.{$index}");
            if ($area instanceof Refusal) {
                return $area;
            }
            $areaKeys[] = $area->id;
        }
        $tools = [];
        foreach ($input->tools as $index => $line) {
            $tool = $this->places->tool($caller, Permission::AccessAreaView, $line['toolId'], "{$prefix}tools.{$index}.toolId");
            if ($tool instanceof Refusal) {
                return $tool;
            }
            $tools[$tool->id] = $line['instructorFirst'];
        }

        return new EventAccess(array_values(array_unique($areaKeys)), $tools, $input->startsBeforeSeconds, $input->endsAfterSeconds, $input->instructorFirstAtOutsideDoors);
    }

    /**
     * The answers of some arrangements, in the order given: the places of all of them read in two
     * statements, each list by name.
     *
     * @param  list<EventAccess>  $arrangements  The arrangements.
     * @return list<EventAccessAnswer>
     */
    public function answers(array $arrangements): array
    {
        $areaKeys = array_values(array_unique(array_merge([], ...array_map(static fn (EventAccess $access): array => $access->areaKeys, $arrangements))));
        $toolKeys = array_values(array_unique(array_merge([], ...array_map(static fn (EventAccess $access): array => array_keys($access->tools), $arrangements))));
        /** @var array<int, Area> $areas */
        $areas = $areaKeys === [] ? [] : Area::query()->whereKey($areaKeys)->orderBy('name')->orderBy('id')->get()->keyBy('id')->all();
        /** @var array<int, Tool> $tools */
        $tools = $toolKeys === [] ? [] : Tool::query()->whereKey($toolKeys)->orderBy('name')->orderBy('id')->get()->keyBy('id')->all();

        $answers = [];
        foreach ($arrangements as $access) {
            $areaSummaries = [];
            foreach ($areas as $key => $area) {
                if (in_array($key, $access->areaKeys, true)) {
                    $areaSummaries[] = new AreaSummary($area->publicId(), $area->name);
                }
            }
            $toolLines = [];
            foreach ($tools as $key => $tool) {
                if (array_key_exists($key, $access->tools)) {
                    $toolLines[] = new EventAccessTool(new ToolSummary($tool->publicId(), $tool->name), $access->tools[$key]);
                }
            }
            $answers[] = new EventAccessAnswer($areaSummaries, $toolLines, $access->startsBeforeSeconds, $access->endsAfterSeconds, $access->instructorFirstAtOutsideDoors);
        }

        return $answers;
    }
}
