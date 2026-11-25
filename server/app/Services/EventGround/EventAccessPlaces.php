<?php

declare(strict_types=1);

namespace App\Services\EventGround;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Events\EventAccess as EventAccessAnswer;
use App\Http\Resources\Events\EventAccessTool;
use App\Http\Resources\Events\EventAccessUnlock;
use App\Http\Resources\Tools\ToolSummary;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Places\NamedPlaces;
use App\Support\Access\AccessSettings;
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
 * answered alike, `unknownReference`, so nobody learns of a place outside their reach. A place already on
 * the record being saved, sent again, is kept without that check: the caller keeps what someone with a say
 * over it named, and names nothing new, so an admin who manages events can save an event or a course whose
 * arrangement names a place they may not see. One left out of a save sent whole is taken away, as the
 * answer shows the caller every place of the arrangement. A door kept unlocked
 * is kept no longer than the setting `doorUnlockMaxSeconds` says at the save (EVT-39). And the answer of a
 * stored arrangement, each place by its summary, by name.
 */
final readonly class EventAccessPlaces
{
    /**
     * @param  NamedPlaces  $places  Finds each place and asks whether the caller reaches it.
     * @param  SettingsReader  $settings  The longest a door is kept unlocked.
     */
    public function __construct(
        private NamedPlaces $places,
        private SettingsReader $settings,
    ) {}

    /**
     * The arrangement an input names, each place found and reached.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  EventAccessInput  $input  The arrangement as sent.
     * @param  string  $prefix  What comes before the input's own fields in the body, as `access.`; empty where it is the body.
     * @param  ?EventAccess  $onRecord  The arrangement the save replaces; null where it makes a new record.
     * @return EventAccess|Refusal A refusal with code `unknownReference` naming the field of an area or a
     *                             tool not found or not the caller's to see; `malformed` naming the time
     *                             of a door kept unlocked longer than the setting allows.
     */
    public function resolve(Caller $caller, EventAccessInput $input, string $prefix, ?EventAccess $onRecord): EventAccess|Refusal
    {
        $keptAreas = $onRecord === null ? [] : $onRecord->areaKeys;
        $keptTools = $onRecord === null ? [] : array_keys($onRecord->tools);
        $areaKeys = [];
        foreach ($input->areaIds as $index => $areaId) {
            $area = $this->places->area($caller, Permission::AccessAreaView, $areaId, "{$prefix}areaIds.{$index}", $keptAreas);
            if ($area instanceof Refusal) {
                return $area;
            }
            $areaKeys[] = $area->id;
        }
        $tools = [];
        foreach ($input->tools as $index => $line) {
            $tool = $this->places->tool($caller, Permission::AccessAreaView, $line['toolId'], "{$prefix}tools.{$index}.toolId", $keptTools);
            if ($tool instanceof Refusal) {
                return $tool;
            }
            $tools[$tool->id] = $line['instructorFirst'];
        }
        $most = $this->settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS);
        $unlocks = [];
        foreach ($input->unlockAreas as $index => $line) {
            if ($line['unlockSeconds'] > $most) {
                $words = 'A door is kept unlocked for at most '.self::hoursAndMinutes($most).'.';

                return new Refusal(RefusalCode::Malformed, $words, "unlockSeconds is at most {$most}, the setting doorUnlockMaxSeconds.", ["{$prefix}unlockAreas.{$index}.unlockSeconds" => $words]);
            }
            $position = array_search($line['areaId'], $input->areaIds, true);
            if ($position === false) {
                throw new \LogicException('A door kept unlocked is one of the areas, as the input\'s check holds.');
            }
            $unlocks[$areaKeys[$position]] = $line['unlockSeconds'];
        }

        return new EventAccess(array_values(array_unique($areaKeys)), $tools, $input->startsBeforeSeconds, $input->endsAfterSeconds, $input->instructorFirstAtOutsideDoors, $unlocks);
    }

    /**
     * A number of seconds in hours and minutes, as a person reads it: "8 hours", "7 hours 30 minutes",
     * "45 minutes", "1 hour 1 minute". Seconds short of a whole minute are left out.
     *
     * @param  int  $seconds  The seconds, at least 60.
     */
    private static function hoursAndMinutes(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours.($hours === 1 ? ' hour' : ' hours');
        }
        if ($minutes > 0 || $hours === 0) {
            $parts[] = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return implode(' ', $parts);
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
            $unlockLines = [];
            foreach ($areas as $key => $area) {
                if (array_key_exists($key, $access->unlockSeconds)) {
                    $unlockLines[] = new EventAccessUnlock(new AreaSummary($area->publicId(), $area->name), $access->unlockSeconds[$key]);
                }
            }
            $answers[] = new EventAccessAnswer($areaSummaries, $toolLines, $access->startsBeforeSeconds, $access->endsAfterSeconds, $access->instructorFirstAtOutsideDoors, $unlockLines);
        }

        return $answers;
    }
}
