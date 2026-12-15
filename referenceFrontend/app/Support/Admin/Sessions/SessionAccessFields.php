<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Omitted;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SessionAccess;
use App\ApiClient\SessionAccessInput;
use App\ApiClient\SessionAccessInputTools;
use App\ApiClient\SessionAccessInputUnlockAreas;
use App\ApiClient\SessionAccessTool;
use App\ApiClient\SessionAccessUnlock;
use Illuminate\Http\Request;

/**
 * The fields of what a registration lets its holder into (docs/design.md EVT-34), as the one partial draws
 * them (resources/views/admin/shared/eventAccessFields.blade.php) for a session's page and for the
 * program form, all under the group {@see GROUP}: the areas ticked, each tool ticked with whether it waits
 * for an instructor, the window before its start and after its end typed in whole minutes and sent as
 * seconds, whether outside doors wait for an instructor, and each ticked door kept unlocked by itself
 * (docs/design.md EVT-39), its time typed in hours and minutes and sent as seconds. It is read whole and sent whole
 * (`access` of changeSession, createProgram and changeProgram). A list drawn disabled for an admin who
 * may not see it carries the places already set as hidden fields, so they are sent as they were. Nothing
 * here judges a place: whether one may be named is the server's to say.
 */
final readonly class SessionAccessFields
{
    /** The group every field is under. */
    public const string GROUP = 'access';

    /** The field that marks the group as drawn, so a form that did not draw it sends nothing of it. */
    public const string SENT = 'sent';

    /** The areas ticked, by id. */
    public const string AREAS = 'areaIds';

    /** The tools, each by its id, with `on` where ticked, `instructorFirst` where it waits, and `unlock` as a door's is, where it is kept switched on for anyone (EVT-39). */
    public const string TOOLS = 'tools';

    /** The minutes before the start the window opens. */
    public const string BEFORE = 'startsBeforeMinutes';

    /** The minutes after the end the window closes. */
    public const string AFTER = 'endsAfterMinutes';

    /** Whether outside doors wait for an instructor, `1` where ticked. */
    public const string OUTSIDE = 'instructorFirstAtOutsideDoors';

    /**
     * The group of fields that carries, for each window's field by its name, the seconds the server
     * answered that the field was drawn from: a field left as drawn sends those seconds exactly, so a
     * window that is not whole minutes is not cut to the minute by a save that does not change it.
     */
    public const string DRAWN_SECONDS = 'drawnSeconds';

    /** The most seconds a window may be: the server's bound. */
    public const int MOST_SECONDS = 7200;

    /** The field the program's change form carries what the group was drawn with, as {@see signature()} writes it. */
    public const string DRAWN = 'drawn';

    /** The minutes each window starts at, on a new program. */
    public const int DEFAULT_MINUTES = 15;

    /** The most minutes a window may be: the server's bound of 7,200 seconds. */
    public const int MOST_MINUTES = 120;

    /** Seconds in a minute. */
    public const int MINUTE = 60;

    /** Seconds in an hour: a door's unlock is typed in hours and minutes. */
    public const int HOUR = 3600;

    /**
     * The doors kept unlocked, each by its area's id, with `on` where "Keep unlocked" is ticked, the
     * `hours` and `minutes` typed, and the seconds the pair was drawn from ({@see UNLOCK_DRAWN}), so one
     * left as drawn sends those seconds exactly.
     */
    public const string UNLOCK = 'unlock';

    /** The field of a door's unlock that carries the seconds its hours and minutes were drawn from. */
    public const string UNLOCK_DRAWN = 'drawnSeconds';

    /** The hidden field of a tool's own line, drawn under the places chosen, which says its ticks were drawn: without it, as for a tool just added, the tool waits for an instructor. */
    public const string LINE = 'line';

    /** The least a door is kept unlocked: the server's bound of a minute. */
    public const int LEAST_UNLOCK_SECONDS = 60;

    /** What a minute field that is not one says. */
    private const string NOT_MINUTES = 'Give a whole number of minutes from 0 to 120.';

    /** What a door's unlock that is not hours and minutes says. */
    private const string NOT_HOURS = 'Give whole hours, and minutes from 0 to 59.';

    /**
     * Whether the form drew the group, and so sends it.
     *
     * @param  Request  $request  The form's request.
     */
    public static function drawn(Request $request): bool
    {
        return (self::group($request)[self::SENT] ?? null) === '1';
    }

    /**
     * The group read whole: the areas and tools in the order drawn, each once, and the window in seconds:
     * the seconds the field was drawn from where it was left as drawn, and otherwise the minutes typed.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $prefix  What comes before the group's own fields in the operation's body, which a
     *                          refusal names: `access.` for a session and a program.
     * @return array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool, unlockSeconds: ?int}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool, unlockAreas: list<array{areaId: string, unlockSeconds: int}>}|Refusal `invalidArgument`, as the API answers one, on the field of a window that is not a whole number of minutes from 0 to 120.
     */
    public static function read(Request $request, string $prefix): array|Refusal
    {
        $group = self::group($request);
        $areaIds = [];
        foreach (is_array($group[self::AREAS] ?? null) ? $group[self::AREAS] : [] as $areaId) {
            if (is_string($areaId) && $areaId !== '' && ! in_array($areaId, $areaIds, true)) {
                $areaIds[] = $areaId;
            }
        }
        $tools = [];
        $faults = [];
        foreach (is_array($group[self::TOOLS] ?? null) ? $group[self::TOOLS] : [] as $toolId => $line) {
            if (is_array($line) && ($line['on'] ?? null) === '1' && (string) $toolId !== '') {
                $unlock = is_array($line[self::UNLOCK] ?? null) ? $line[self::UNLOCK] : [];
                $seconds = ($unlock['on'] ?? null) === '1' ? self::unlockSeconds($unlock) : null;
                if (($unlock['on'] ?? null) === '1' && $seconds === null) {
                    $faults[$prefix.'tools.'.count($tools).'.unlockSeconds'] = self::NOT_HOURS;
                }
                // A tool added on the form has no line of its own yet, and waits for an instructor to start
                // with; one drawn with its line says so by its tick.
                $waits = array_key_exists(self::LINE, $line) ? ($line['instructorFirst'] ?? null) === '1' : ! array_key_exists('instructorFirst', $line) || $line['instructorFirst'] === '1';
                $tools[] = ['toolId' => (string) $toolId, 'instructorFirst' => $waits, 'unlockSeconds' => $seconds];
            }
        }
        $before = self::seconds($group, self::BEFORE);
        $after = self::seconds($group, self::AFTER);
        if ($before === null) {
            $faults[$prefix.'startsBeforeSeconds'] = self::NOT_MINUTES;
        }
        if ($after === null) {
            $faults[$prefix.'endsAfterSeconds'] = self::NOT_MINUTES;
        }
        $unlockAreas = [];
        foreach (self::unlockOrder($group) as $index => $areaId) {
            $line = is_array($group[self::UNLOCK] ?? null) ? ($group[self::UNLOCK][$areaId] ?? null) : null;
            $seconds = is_array($line) ? self::unlockSeconds($line) : null;
            if ($seconds === null) {
                $faults[$prefix.'unlockAreas.'.$index.'.unlockSeconds'] = self::NOT_HOURS;

                continue;
            }
            $unlockAreas[] = ['areaId' => $areaId, 'unlockSeconds' => $seconds];
        }
        if ($faults !== [] || $before === null || $after === null) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some of what was entered needs another look.', 'The frontend could not send a window that is not a whole number of minutes from 0 to 120, or a door\'s unlock that is not hours and minutes.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return [
            'areaIds' => $areaIds,
            'tools' => $tools,
            'startsBeforeSeconds' => $before,
            'endsAfterSeconds' => $after,
            'instructorFirstAtOutsideDoors' => ($group[self::OUTSIDE] ?? null) === '1',
            'unlockAreas' => $unlockAreas,
        ];
    }

    /**
     * The doors sent kept unlocked, in the order sent: each area ticked whose "Keep unlocked" is ticked,
     * once. Its place in the list is the index a refusal at `unlockAreas.{i}` names.
     *
     * @param  array<array-key, mixed>  $group  The group as sent.
     * @return list<string> Each door's area id.
     */
    public static function unlockOrder(array $group): array
    {
        $unlock = is_array($group[self::UNLOCK] ?? null) ? $group[self::UNLOCK] : [];
        $order = [];
        foreach (is_array($group[self::AREAS] ?? null) ? $group[self::AREAS] : [] as $areaId) {
            if (is_string($areaId) && $areaId !== '' && ! in_array($areaId, $order, true) && is_array($unlock[$areaId] ?? null) && ($unlock[$areaId]['on'] ?? null) === '1') {
                $order[] = $areaId;
            }
        }

        return $order;
    }

    /**
     * The time a door is kept unlocked when the form draws it not set yet: the window around the session
     * (the time before, the session's length and the time after), cut at the limit; the limit where the
     * length is not known. Never less than the server's least.
     *
     * @param  int  $beforeSeconds  The window before the start, as set.
     * @param  int  $afterSeconds  The window after the end, as set.
     * @param  ?int  $lengthSeconds  The session's length, or the program's; null where none is known.
     * @param  ?int  $limitSeconds  The limit readOrganization answers; null where it could not be read.
     */
    public static function startingUnlock(int $beforeSeconds, int $afterSeconds, ?int $lengthSeconds, ?int $limitSeconds): int
    {
        $seconds = $lengthSeconds === null ? ($limitSeconds ?? $beforeSeconds + $afterSeconds) : $beforeSeconds + $lengthSeconds + $afterSeconds;
        if ($limitSeconds !== null) {
            $seconds = min($seconds, $limitSeconds);
        }

        return max($seconds, self::LEAST_UNLOCK_SECONDS);
    }

    /**
     * The `access` a session or a program is changed with, or a program made with.
     *
     * @param  array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool, unlockSeconds: ?int}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool, unlockAreas: list<array{areaId: string, unlockSeconds: int}>}  $read  The group as {@see read()} gave it.
     */
    public static function toInput(array $read): SessionAccessInput
    {
        return new SessionAccessInput(
            $read['areaIds'],
            array_map(static fn (array $tool): SessionAccessInputTools => new SessionAccessInputTools($tool['toolId'], $tool['instructorFirst'], $tool['unlockSeconds'] ?? Omitted::Field), $read['tools']),
            $read['startsBeforeSeconds'],
            $read['endsAfterSeconds'],
            $read['instructorFirstAtOutsideDoors'],
            array_map(static fn (array $unlock): SessionAccessInputUnlockAreas => new SessionAccessInputUnlockAreas($unlock['areaId'], $unlock['unlockSeconds']), $read['unlockAreas']),
        );
    }

    /**
     * What an arrangement is, written so that two of them compare: the areas and the tools each sorted by
     * id, the window, the outside doors and the doors kept unlocked, each sorted by id with its seconds.
     * The program's change form carries it of what it drew, and
     * sends `access` only where what is sent differs.
     *
     * @param  array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool, unlockSeconds: ?int}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool, unlockAreas: list<array{areaId: string, unlockSeconds: int}>}  $read  The group as {@see read()} gave it, or as {@see ofAnswer()} gives the server's.
     */
    public static function signature(array $read): string
    {
        $areas = $read['areaIds'];
        sort($areas);
        $tools = array_map(static fn (array $tool): string => $tool['toolId'].($tool['instructorFirst'] ? ':1' : ':0').':'.($tool['unlockSeconds'] ?? '-'), $read['tools']);
        sort($tools);
        $unlocks = array_map(static fn (array $unlock): string => $unlock['areaId'].':'.$unlock['unlockSeconds'], $read['unlockAreas']);
        sort($unlocks);

        return implode(' ', $areas).'|'.implode(' ', $tools).'|'.$read['startsBeforeSeconds'].'|'.$read['endsAfterSeconds'].'|'.($read['instructorFirstAtOutsideDoors'] ? '1' : '0').'|'.implode(' ', $unlocks);
    }

    /**
     * An arrangement as the server answered it, in the shape {@see read()} gives; null gives a new
     * program's start: no place, 15 minutes before and after, outside doors waiting, and no door kept
     * unlocked.
     *
     * @param  ?SessionAccess  $access  The server's answer; null for a new program.
     * @return array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool, unlockSeconds: ?int}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool, unlockAreas: list<array{areaId: string, unlockSeconds: int}>}
     */
    public static function ofAnswer(?SessionAccess $access): array
    {
        if ($access === null) {
            return ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => self::DEFAULT_MINUTES * self::MINUTE, 'endsAfterSeconds' => self::DEFAULT_MINUTES * self::MINUTE, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []];
        }

        return [
            'areaIds' => array_map(static fn (Reference $area): string => $area->id, $access->areas),
            'tools' => array_map(static fn (SessionAccessTool $line): array => ['toolId' => $line->tool->id, 'instructorFirst' => $line->instructorFirst, 'unlockSeconds' => $line->unlockSeconds], $access->tools),
            'startsBeforeSeconds' => $access->startsBeforeSeconds,
            'endsAfterSeconds' => $access->endsAfterSeconds,
            'instructorFirstAtOutsideDoors' => $access->instructorFirstAtOutsideDoors,
            'unlockAreas' => array_map(static fn (SessionAccessUnlock $unlock): array => ['areaId' => $unlock->area->id, 'unlockSeconds' => $unlock->unlockSeconds], $access->unlockAreas),
        ];
    }

    /**
     * The group as sent.
     *
     * @param  Request  $request  The form's request.
     * @return array<array-key, mixed>
     */
    private static function group(Request $request): array
    {
        $group = $request->request->all()[self::GROUP] ?? null;

        return is_array($group) ? $group : [];
    }

    /**
     * A window's field in seconds: those it was drawn from where the minutes typed are the minutes drawn,
     * and otherwise the minutes typed.
     *
     * @param  array<array-key, mixed>  $group  The group as sent.
     * @param  string  $field  The window's field.
     * @return ?int Null where what was typed is not a whole number of minutes from 0 to 120.
     */
    private static function seconds(array $group, string $field): ?int
    {
        $minutes = self::minutes(is_string($group[$field] ?? null) ? $group[$field] : null);
        if ($minutes === null) {
            return null;
        }
        $drawn = is_array($group[self::DRAWN_SECONDS] ?? null) ? ($group[self::DRAWN_SECONDS][$field] ?? null) : null;
        $drawnSeconds = is_string($drawn) && preg_match('/^[0-9]{1,4}$/', $drawn) === 1 ? (int) $drawn : null;

        return $drawnSeconds !== null && $drawnSeconds <= self::MOST_SECONDS && intdiv($drawnSeconds, self::MINUTE) === $minutes ? $drawnSeconds : $minutes * self::MINUTE;
    }

    /**
     * A door's unlock in seconds: those it was drawn from where the hours and minutes typed are those
     * drawn, and otherwise the hours and minutes typed. An empty field counts as none of its unit. The
     * limit is the server's to judge, in its words.
     *
     * @param  array<array-key, mixed>  $line  The door's unlock as sent.
     * @return ?int Null where it is not whole hours and minutes from 0 to 59, or is nothing at all.
     */
    private static function unlockSeconds(array $line): ?int
    {
        $hoursTyped = is_string($line['hours'] ?? null) ? trim($line['hours']) : '';
        $minutesTyped = is_string($line['minutes'] ?? null) ? trim($line['minutes']) : '';
        if (($hoursTyped === '' && $minutesTyped === '') || preg_match('/^[0-9]{0,3}$/', $hoursTyped) !== 1 || preg_match('/^[0-9]{0,2}$/', $minutesTyped) !== 1) {
            return null;
        }
        $hours = (int) $hoursTyped;
        $minutes = (int) $minutesTyped;
        if ($minutes >= 60) {
            return null;
        }
        $drawn = $line[self::UNLOCK_DRAWN] ?? null;
        $drawnSeconds = is_string($drawn) && preg_match('/^[0-9]{1,7}$/', $drawn) === 1 ? (int) $drawn : null;
        if ($drawnSeconds !== null && intdiv($drawnSeconds, self::HOUR) === $hours && intdiv($drawnSeconds % self::HOUR, self::MINUTE) === $minutes) {
            return $drawnSeconds;
        }

        return $hours * self::HOUR + $minutes * self::MINUTE;
    }

    /**
     * A field typed as a whole number of minutes from 0 to {@see MOST_MINUTES}.
     *
     * @param  ?string  $typed  What was typed; null where it was not sent as text.
     * @return ?int Null where it is not one.
     */
    private static function minutes(?string $typed): ?int
    {
        if ($typed === null || preg_match('/^[0-9]{1,3}$/', trim($typed)) !== 1) {
            return null;
        }
        $minutes = (int) trim($typed);

        return $minutes <= self::MOST_MINUTES ? $minutes : null;
    }
}
