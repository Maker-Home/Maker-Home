<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\AreaSummary;
use App\ApiClient\EventAccess;
use App\ApiClient\EventAccessInput;
use App\ApiClient\EventAccessInputTools;
use App\ApiClient\EventAccessTool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetEventAccessRequest;
use App\ApiClient\SetEventAccessRequestTools;
use Illuminate\Http\Request;

/**
 * The fields of what a registration lets its holder into (docs/design.md EVT-34), as the one partial draws
 * them (resources/views/admin/shared/eventAccessFields.blade.php) for an event's Access form and for the
 * course form, all under the group {@see GROUP}: the areas ticked, each tool ticked with whether it waits
 * for an instructor, the window before and after each meeting typed in whole minutes and sent as
 * seconds, and whether outside doors wait for an instructor. It is read whole and sent whole
 * (setEventAccess, and `access` of createCourse and changeCourse). A list drawn disabled for an admin who
 * may not see it carries the places already set as hidden fields, so they are sent as they were. Nothing
 * here judges a place: whether one may be named is the server's to say.
 */
final readonly class EventAccessFields
{
    /** The group every field is under. */
    public const string GROUP = 'access';

    /** The field that marks the group as drawn, so a form that did not draw it sends nothing of it. */
    public const string SENT = 'sent';

    /** The areas ticked, by id. */
    public const string AREAS = 'areaIds';

    /** The tools, each by its id, with `on` where ticked and `instructorFirst` where it waits. */
    public const string TOOLS = 'tools';

    /** The minutes before each meeting the window opens. */
    public const string BEFORE = 'startsBeforeMinutes';

    /** The minutes after each meeting the window closes. */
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

    /** The field the course's change form carries what the group was drawn with, as {@see signature()} writes it. */
    public const string DRAWN = 'drawn';

    /** The minutes each window starts at, on a new course. */
    public const int DEFAULT_MINUTES = 15;

    /** The most minutes a window may be: the server's bound of 7,200 seconds. */
    public const int MOST_MINUTES = 120;

    /** Seconds in a minute. */
    public const int MINUTE = 60;

    /** What a minute field that is not one says. */
    private const string NOT_MINUTES = 'Give a whole number of minutes from 0 to 120.';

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
     *                          refusal names: empty for setEventAccess, `access.` for a course.
     * @return array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool}|Refusal `malformed`, as the API answers one, on the field of a window that is not a whole number of minutes from 0 to 120.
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
        foreach (is_array($group[self::TOOLS] ?? null) ? $group[self::TOOLS] : [] as $toolId => $line) {
            if (is_array($line) && ($line['on'] ?? null) === '1' && (string) $toolId !== '') {
                $tools[] = ['toolId' => (string) $toolId, 'instructorFirst' => ($line['instructorFirst'] ?? null) === '1'];
            }
        }
        $faults = [];
        $before = self::seconds($group, self::BEFORE);
        $after = self::seconds($group, self::AFTER);
        if ($before === null) {
            $faults[$prefix.'startsBeforeSeconds'] = self::NOT_MINUTES;
        }
        if ($after === null) {
            $faults[$prefix.'endsAfterSeconds'] = self::NOT_MINUTES;
        }
        if ($before === null || $after === null) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was entered needs another look.', 'The frontend could not send a window that is not a whole number of minutes from 0 to 120.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return [
            'areaIds' => $areaIds,
            'tools' => $tools,
            'startsBeforeSeconds' => $before,
            'endsAfterSeconds' => $after,
            'instructorFirstAtOutsideDoors' => ($group[self::OUTSIDE] ?? null) === '1',
        ];
    }

    /**
     * The body of setEventAccess.
     *
     * @param  array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool}  $read  The group as {@see read()} gave it.
     */
    public static function toSet(array $read): SetEventAccessRequest
    {
        return new SetEventAccessRequest(
            $read['areaIds'],
            array_map(static fn (array $tool): SetEventAccessRequestTools => new SetEventAccessRequestTools($tool['toolId'], $tool['instructorFirst']), $read['tools']),
            $read['startsBeforeSeconds'],
            $read['endsAfterSeconds'],
            $read['instructorFirstAtOutsideDoors'],
        );
    }

    /**
     * The `access` a course is made or changed with.
     *
     * @param  array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool}  $read  The group as {@see read()} gave it.
     */
    public static function toInput(array $read): EventAccessInput
    {
        return new EventAccessInput(
            $read['areaIds'],
            array_map(static fn (array $tool): EventAccessInputTools => new EventAccessInputTools($tool['toolId'], $tool['instructorFirst']), $read['tools']),
            $read['startsBeforeSeconds'],
            $read['endsAfterSeconds'],
            $read['instructorFirstAtOutsideDoors'],
        );
    }

    /**
     * What an arrangement is, written so that two of them compare: the areas and the tools each sorted by
     * id, the window and the outside doors. The course's change form carries it of what it drew, and
     * sends `access` only where what is sent differs.
     *
     * @param  array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool}  $read  The group as {@see read()} gave it, or as {@see ofAnswer()} gives the server's.
     */
    public static function signature(array $read): string
    {
        $areas = $read['areaIds'];
        sort($areas);
        $tools = array_map(static fn (array $tool): string => $tool['toolId'].($tool['instructorFirst'] ? ':1' : ':0'), $read['tools']);
        sort($tools);

        return implode(' ', $areas).'|'.implode(' ', $tools).'|'.$read['startsBeforeSeconds'].'|'.$read['endsAfterSeconds'].'|'.($read['instructorFirstAtOutsideDoors'] ? '1' : '0');
    }

    /**
     * An arrangement as the server answered it, in the shape {@see read()} gives; null gives a new
     * course's start: no place, 15 minutes before and after, and outside doors waiting.
     *
     * @param  ?EventAccess  $access  The server's answer; null for a new course.
     * @return array{areaIds: list<string>, tools: list<array{toolId: string, instructorFirst: bool}>, startsBeforeSeconds: int, endsAfterSeconds: int, instructorFirstAtOutsideDoors: bool}
     */
    public static function ofAnswer(?EventAccess $access): array
    {
        if ($access === null) {
            return ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => self::DEFAULT_MINUTES * self::MINUTE, 'endsAfterSeconds' => self::DEFAULT_MINUTES * self::MINUTE, 'instructorFirstAtOutsideDoors' => true];
        }

        return [
            'areaIds' => array_map(static fn (AreaSummary $area): string => $area->id, $access->areas),
            'tools' => array_map(static fn (EventAccessTool $line): array => ['toolId' => $line->tool->id, 'instructorFirst' => $line->instructorFirst], $access->tools),
            'startsBeforeSeconds' => $access->startsBeforeSeconds,
            'endsAfterSeconds' => $access->endsAfterSeconds,
            'instructorFirstAtOutsideDoors' => $access->instructorFirstAtOutsideDoors,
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
