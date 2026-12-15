<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Reference;
use App\Http\Resources\Sessions\SessionAccess as SessionAccessResource;
use App\Http\Resources\Sessions\SessionAccessTool;
use App\Http\Resources\Sessions\SessionAccessUnlock;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Places\NamedPlaces;
use App\Services\Tools\Tools;
use App\Support\Access\AccessSettings;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionAccessInput;

/**
 * The places a session's or a program's access names (docs/design.md EVT-34, SEC-10, PRM-5): each area and
 * tool sent is found, not retired, and in the caller's reach by `access.area.view`: an area itself, and a
 * tool by its area, or for a tool in no area for every record. What a class opens is named by someone with
 * a say over the place, so `access.tool.view`, which every member in good standing holds, reaches no tool
 * here. One that does not exist, is retired or is not the caller's to see is
 * answered alike, `unknownReference`, so nobody learns of a place outside their reach.
 *
 * A place the caller may not see is kept exactly as it stands on each record a save reaches, so an admin
 * who manages sessions can save a session or a program whose arrangement names such a place, and changes
 * nothing of how it is opened. Sent again, it must be on the record the path names and say what that
 * record says of it: a tool's wait for an instructor, an area's door kept unlocked or not and for how long.
 * Any difference is refused as a place newly named is. Left out, it is kept all the same; and on each session
 * of a range it stays on the sessions it was on, with what each says of it, and reaches no other
 * ({@see keep()}). The window and whether an outside door waits for an instructor are the arrangement's
 * own, but they change how every place on it opens: while the record holds a place the caller may not
 * see, a change of either is refused as a change of that place is, and sent unchanged they pass. The
 * session's own times are not held by this. A door kept unlocked
 * is kept no longer than the setting `doorUnlockMaxSeconds` says at the save (EVT-39). And the answer of a
 * stored arrangement, each place by its summary, by name.
 */
final readonly class SessionAccessPlaces
{
    /**
     * @param  NamedPlaces  $places  Finds each place and asks whether the caller reaches it.
     * @param  SettingsReader  $settings  The longest a door is kept unlocked.
     * @param  Areas  $areas  Finds an area kept on the record that the caller may not see.
     * @param  Tools  $tools  Finds a tool kept on the record that the caller may not see.
     */
    public function __construct(
        private NamedPlaces $places,
        private SettingsReader $settings,
        private Areas $areas,
        private Tools $tools,
    ) {}

    /**
     * The arrangement an input names, each place found and reached, or kept unchanged from the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  SessionAccessInput  $input  The arrangement as sent.
     * @param  string  $prefix  What comes before the input's own fields in the body, as `access.`; empty where it is the body.
     * @param  ?SessionAccess  $onRecord  The arrangement of the record the path names, which the save replaces; null where it makes a new record.
     * @return SessionAccess|Refusal A refusal with code `unknownReference` naming the field of an area or a
     *                               tool not found, or not the caller's to see and not on the record as sent,
     *                               or naming the window or the outside doors changed while the record holds
     *                               a place the caller may not see;
     *                               `invalidArgument` naming the time of a door kept unlocked longer than the
     *                               setting allows, but for one kept as the record holds it.
     */
    public function resolve(Caller $caller, SessionAccessInput $input, string $prefix, ?SessionAccess $onRecord): SessionAccess|Refusal
    {
        $sentUnlocks = [];
        foreach ($input->unlockAreas as $line) {
            $sentUnlocks[$line['areaId']] = $line['unlockSeconds'];
        }
        $areaKeys = [];
        $keptAreas = [];
        foreach ($input->areaIds as $index => $areaId) {
            $area = $this->places->area($caller, Permission::AccessAreaView, $areaId, "{$prefix}areaIds.{$index}");
            if ($area instanceof Refusal) {
                $kept = $this->areas->inUseForUpdate($areaId);
                if ($kept === null || $onRecord === null || ! in_array($kept->id, $onRecord->areaKeys, true)
                    || ($onRecord->unlockSeconds[$kept->id] ?? null) !== ($sentUnlocks[$areaId] ?? null)) {
                    return $area;
                }
                $area = $kept;
                $keptAreas[$areaId] = true;
            }
            $areaKeys[] = $area->id;
        }
        $tools = [];
        $keptTools = [];
        $toolUnlocks = [];
        foreach ($input->tools as $index => $line) {
            $tool = $this->places->tool($caller, Permission::AccessAreaView, $line['toolId'], "{$prefix}tools.{$index}.toolId");
            if ($tool instanceof Refusal) {
                $kept = $this->tools->inUseForUpdate($line['toolId']);
                if ($kept === null || $onRecord === null || ($onRecord->tools[$kept->id] ?? null) !== $line['instructorFirst']
                    || ($onRecord->toolUnlockSeconds[$kept->id] ?? null) !== $line['unlockSeconds']) {
                    return $tool;
                }
                $tool = $kept;
                $keptTools[$tool->id] = true;
            }
            $tools[$tool->id] = $line['instructorFirst'];
            if ($line['unlockSeconds'] !== null) {
                $toolUnlocks[$tool->id] = [$index, $line['unlockSeconds']];
            }
        }
        $windowRefused = $onRecord === null ? null : $this->windowRefused($caller, $input, $prefix, $onRecord);
        if ($windowRefused !== null) {
            return $windowRefused;
        }
        $most = $this->settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS);
        $unlocks = [];
        foreach ($input->unlockAreas as $index => $line) {
            // A door the caller may not see is sent as the record holds it, so a setting lowered since
            // never refuses a time they cannot change.
            if ($line['unlockSeconds'] > $most && ! isset($keptAreas[$line['areaId']])) {
                $words = 'A door is kept unlocked for at most '.self::hoursAndMinutes($most).'.';

                return new Refusal(RefusalCode::InvalidArgument, $words, "unlockSeconds is at most {$most}, the setting doorUnlockMaxSeconds.", ["{$prefix}unlockAreas.{$index}.unlockSeconds" => $words]);
            }
            $position = array_search($line['areaId'], $input->areaIds, true);
            if ($position === false) {
                throw new \LogicException('A door kept unlocked is one of the areas, as the input\'s check holds.');
            }
            $unlocks[$areaKeys[$position]] = $line['unlockSeconds'];
        }
        $toolSeconds = [];
        foreach ($toolUnlocks as $toolKey => [$index, $seconds]) {
            if ($seconds > $most && ! isset($keptTools[$toolKey])) {
                $words = 'A tool is kept unlocked for at most '.self::hoursAndMinutes($most).'.';

                return new Refusal(RefusalCode::InvalidArgument, $words, "unlockSeconds is at most {$most}, the setting doorUnlockMaxSeconds.", ["{$prefix}tools.{$index}.unlockSeconds" => $words]);
            }
            $toolSeconds[$toolKey] = $seconds;
        }

        return new SessionAccess(array_values(array_unique($areaKeys)), $tools, $input->startsBeforeSeconds, $input->endsAfterSeconds, $input->instructorFirstAtOutsideDoors, $unlocks, $toolSeconds);
    }

    /**
     * The refusal of a change of the window or of whether an outside door waits for an instructor, while
     * the record holds a place the caller may not see: the refusal that place's own change gets, naming the
     * field changed. Null where neither changes, or the caller sees every place on the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  SessionAccessInput|SessionAccess  $input  The arrangement as sent, or as resolved from it.
     * @param  string  $prefix  What comes before the input's own fields in the body.
     * @param  SessionAccess  $onRecord  The arrangement of the record, read under its lock where it has one.
     */
    private function windowRefused(Caller $caller, SessionAccessInput|SessionAccess $input, string $prefix, SessionAccess $onRecord): ?Refusal
    {
        $field = match (true) {
            $input->startsBeforeSeconds !== $onRecord->startsBeforeSeconds => 'startsBeforeSeconds',
            $input->endsAfterSeconds !== $onRecord->endsAfterSeconds => 'endsAfterSeconds',
            $input->instructorFirstAtOutsideDoors !== $onRecord->instructorFirstAtOutsideDoors => 'instructorFirstAtOutsideDoors',
            default => null,
        };
        if ($field === null) {
            return null;
        }
        foreach ($onRecord->areaKeys === [] ? [] : Area::query()->whereKey($onRecord->areaKeys)->orderBy('id')->get() as $area) {
            if (! $this->places->isAuthorized($caller, Permission::AccessAreaView, $area)) {
                $refused = $this->places->area($caller, Permission::AccessAreaView, $area->public_id, $prefix.$field);

                return $refused instanceof Refusal ? $refused : null;
            }
        }
        $toolKeys = array_keys($onRecord->tools);
        foreach ($toolKeys === [] ? [] : Tool::query()->whereKey($toolKeys)->orderBy('id')->get() as $tool) {
            if (! $this->places->isAuthorized($caller, Permission::AccessAreaView, $tool)) {
                $refused = $this->places->tool($caller, Permission::AccessAreaView, $tool->public_id, $prefix.$field);

                return $refused instanceof Refusal ? $refused : null;
            }
        }

        return null;
    }

    /**
     * What one record is given by a save: the places of the arrangement resolved that the caller may see,
     * as sent, and the places of the record's own arrangement that the caller may not see, exactly as the
     * record holds them; a place the caller may not see that the record does not hold is not given it,
     * whatever was sent. The window and the outside doors are as sent.
     *
     * Where the record holds a place the caller may not see, its window and whether its outside doors wait
     * for an instructor stay as they stand: a save that would change either is refused as a change of that
     * place is, on each session of a range alike, so the whole save is refused and nothing is written.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  SessionAccess  $resolved  The arrangement {@see resolve()} gave.
     * @param  SessionAccess  $own  The record's arrangement now, read under its lock where it has one.
     * @param  string  $prefix  What comes before the arrangement's own fields in the body, as `access.`.
     * @return SessionAccess|Refusal A refusal with code `unknownReference` naming the field of the window or of
     *                               the outside doors changed while the record holds a place the caller may
     *                               not see.
     */
    public function keep(Caller $caller, SessionAccess $resolved, SessionAccess $own, string $prefix): SessionAccess|Refusal
    {
        $windowRefused = $this->windowRefused($caller, $resolved, $prefix, $own);
        if ($windowRefused !== null) {
            return $windowRefused;
        }
        $areaKeys = array_values(array_unique([...$resolved->areaKeys, ...$own->areaKeys]));
        $toolKeys = array_values(array_unique([...array_keys($resolved->tools), ...array_keys($own->tools)]));
        $seenAreas = [];
        foreach ($areaKeys === [] ? [] : Area::query()->whereKey($areaKeys)->get() as $area) {
            $seenAreas[$area->id] = $this->places->isAuthorized($caller, Permission::AccessAreaView, $area);
        }
        $seenTools = [];
        foreach ($toolKeys === [] ? [] : Tool::query()->whereKey($toolKeys)->get() as $tool) {
            $seenTools[$tool->id] = $this->places->isAuthorized($caller, Permission::AccessAreaView, $tool);
        }
        $areas = [];
        $unlocks = [];
        foreach ([[$resolved, true], [$own, false]] as [$arrangement, $seen]) {
            foreach ($arrangement->areaKeys as $key) {
                if (($seenAreas[$key] ?? false) === $seen) {
                    $areas[] = $key;
                    if (array_key_exists($key, $arrangement->unlockSeconds)) {
                        $unlocks[$key] = $arrangement->unlockSeconds[$key];
                    }
                }
            }
        }
        $tools = [];
        $toolUnlocks = [];
        foreach ([[$resolved, true], [$own, false]] as [$arrangement, $seen]) {
            foreach ($arrangement->tools as $key => $instructorFirst) {
                if (($seenTools[$key] ?? false) === $seen) {
                    $tools[$key] = $instructorFirst;
                    if (array_key_exists($key, $arrangement->toolUnlockSeconds)) {
                        $toolUnlocks[$key] = $arrangement->toolUnlockSeconds[$key];
                    }
                }
            }
        }

        return new SessionAccess(array_values(array_unique($areas)), $tools, $resolved->startsBeforeSeconds, $resolved->endsAfterSeconds, $resolved->instructorFirstAtOutsideDoors, $unlocks, $toolUnlocks);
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
     * @param  list<SessionAccess>  $arrangements  The arrangements.
     * @return list<SessionAccessResource>
     */
    public function getResources(array $arrangements): array
    {
        $areaKeys = array_values(array_unique(array_merge([], ...array_map(static fn (SessionAccess $access): array => $access->areaKeys, $arrangements))));
        $toolKeys = array_values(array_unique(array_merge([], ...array_map(static fn (SessionAccess $access): array => array_keys($access->tools), $arrangements))));
        /** @var array<int, Area> $areas */
        $areas = $areaKeys === [] ? [] : Area::query()->whereKey($areaKeys)->orderBy('name')->orderBy('id')->get()->keyBy('id')->all();
        /** @var array<int, Tool> $tools */
        $tools = $toolKeys === [] ? [] : Tool::query()->whereKey($toolKeys)->orderBy('name')->orderBy('id')->get()->keyBy('id')->all();

        $resources = [];
        foreach ($arrangements as $access) {
            $areaSummaries = [];
            foreach ($areas as $key => $area) {
                if (in_array($key, $access->areaKeys, true)) {
                    $areaSummaries[] = Reference::of($area);
                }
            }
            $toolLines = [];
            foreach ($tools as $key => $tool) {
                if (array_key_exists($key, $access->tools)) {
                    $toolLines[] = new SessionAccessTool(Reference::of($tool), $access->tools[$key], $access->toolUnlockSeconds[$key] ?? null);
                }
            }
            $unlockLines = [];
            foreach ($areas as $key => $area) {
                if (array_key_exists($key, $access->unlockSeconds)) {
                    $unlockLines[] = new SessionAccessUnlock(Reference::of($area), $access->unlockSeconds[$key]);
                }
            }
            $resources[] = new SessionAccessResource($areaSummaries, $toolLines, $access->startsBeforeSeconds, $access->endsAfterSeconds, $access->instructorFirstAtOutsideDoors, $unlockLines);
        }

        return $resources;
    }
}
