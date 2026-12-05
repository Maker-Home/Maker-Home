<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccessRecord;
use App\ApiClient\EventAccess;
use App\ApiClient\EventAccessTool;
use App\ApiClient\EventAccessUnlock;
use App\ApiClient\Reference;

/**
 * What an event's Access card, its Access fields and its Access log say (docs/design.md EVT-34, EVT-37): the doors
 * and tools a registration opens, each by the name the server gives it, the window around each meeting,
 * whether outside doors wait for an instructor, each door kept unlocked by itself and for how long
 * (EVT-39), and of each scan of a pass or unlock of a door, its answer. Every value comes
 * from the server's answer; nothing here decides what a pass opens.
 */
final readonly class EventAccessWords
{
    /** What the card says under its facts. */
    public const string NOTHING_OPENS = 'With no door or tool named, a registration checks in and opens nothing.';

    /** What the card says of a list with nothing in it. */
    public const string NONE = 'None';

    /** The hint under each list of the form: the server's limit. */
    public const string MOST = '25 at most.';

    /** The hint of each tick that makes a place wait for an instructor. */
    public const string WAITS_HINT = 'Until instructors\' scans are recorded, a place that waits refuses every pass.';

    /** What the course form says under its Access fields: a change of the course reaches no class made. */
    public const string COURSE_KEEPS = 'Classes already scheduled keep the access they have.';

    /** What a list says under it where it draws a retired place still set. */
    public const string RETIRED_HINT = 'Remove a retired place to save.';

    /** The label of the one line of the places a registration also unlocks. */
    public const string LINE = 'During a class, also unlock an area or tool';

    /** What the line's add control says. */
    public const string ADD = '+ Add';

    /** The hint under the minutes around each meeting. */
    public const string WINDOW_HINT = 'Around each meeting, for everyone registered.';

    /** What a place on the line says it is: an area. */
    public const string AREA = 'Area';

    /** What a place on the line says it is: a tool. */
    public const string TOOL = 'Tool';

    /** The heading over what each chosen place does beyond opening. */
    public const string EACH_PLACE = 'For each place';

    /** What follows the name of a retired place still set. */
    public const string RETIRED_MARK = '(retired)';

    /** What the Access log says with no scan. */
    public const string NO_SCANS = 'Nobody has scanned in for this class yet.';

    /** What the Access log says where the server asks the admin to confirm it is them first. */
    public const string CONFIRM_FIRST = 'Confirm it is you to see who came in.';

    /** Seconds in a minute: the window is typed and shown in minutes. */
    public const int MINUTE = 60;

    /** Seconds in an hour: a door's unlock is typed and shown in hours and minutes. */
    public const int HOUR = 3600;

    /** The tick beside a door that keeps it unlocked by itself. */
    public const string KEEP_UNLOCKED = 'Keep unlocked';

    /** The tick that keeps a tool switched on for anyone, from the window's opening (EVT-39). */
    public const string KEEP_ON = 'Keep switched on';

    /** What a tool kept switched on means. */
    public const string TOOL_UNLOCK_HINT = 'A tool kept switched on runs for anyone from when the access opens, with nobody signed in and nobody recorded.';

    /** What stands between that tick and its hours and minutes. */
    public const string FOR = 'for';

    /** The unit after a door's unlock hours, and their field's label. */
    public const string HOURS = 'hours';

    /** The unit after a door's unlock minutes, and their field's label. */
    public const string MINUTES = 'minutes';

    /** What the Access log's answer says of a door kept unlocked, before its moment. */
    public const string UNLOCKED_UNTIL = 'until';

    /**
     * The hint under a door's unlock: "From 15 minutes before each meeting. Up to 8 hours. Anyone can walk
     * in, unrecorded." The limit is left out where it could not be read.
     *
     * @param  int  $beforeSeconds  The window before each meeting, as the form draws it.
     * @param  ?int  $limitSeconds  The limit readOrganization answers; null where it could not be read.
     */
    public static function unlockHint(int $beforeSeconds, ?int $limitSeconds): string
    {
        $from = $beforeSeconds === 0 ? 'From the start of each meeting.' : 'From '.self::minutes($beforeSeconds).' before each meeting.';

        return $from.($limitSeconds === null ? '' : ' Up to '.self::duration($limitSeconds).'.').' Anyone can walk in, unrecorded.';
    }

    /**
     * Each door kept unlocked, in the server's order: "Wood shop: kept unlocked for 2 hours 30 minutes from
     * 15 minutes before each meeting."; empty for none.
     *
     * @param  EventAccess  $access  The event's access, as the server answered it.
     * @return list<string>
     */
    public static function unlocks(EventAccess $access): array
    {
        $from = $access->startsBeforeSeconds === 0 ? 'from the start of each meeting.' : 'from '.self::minutes($access->startsBeforeSeconds).' before each meeting.';

        return array_map(static fn (EventAccessUnlock $unlock): string => $unlock->area->name.': kept unlocked for '.self::duration($unlock->unlockSeconds).' '.$from, $access->unlockAreas);
    }

    /**
     * A length in hours and minutes: "8 hours", "2 hours 30 minutes", "1 hour", "45 minutes"; seconds
     * that are not whole minutes are said too.
     *
     * @param  int  $seconds  The seconds, as the server answered them.
     */
    public static function duration(int $seconds): string
    {
        $hours = intdiv($seconds, self::HOUR);
        $left = $seconds % self::HOUR;
        $hourWords = $hours.($hours === 1 ? ' hour' : ' hours');

        return match (true) {
            $hours === 0 => self::minutes($left),
            $left === 0 => $hourWords,
            default => $hourWords.' '.self::minutes($left),
        };
    }

    /**
     * The doors, the areas by name in the server's order, or "None".
     *
     * @param  EventAccess  $access  The event's access, as the server answered it.
     */
    public static function doors(EventAccess $access): string
    {
        $names = array_map(static fn (Reference $area): string => $area->name, $access->areas);

        return $names === [] ? self::NONE : implode(', ', $names);
    }

    /**
     * Each tool by name with whether it waits for an instructor, in the server's order; empty for none.
     *
     * @param  EventAccess  $access  The event's access, as the server answered it.
     * @return list<string>
     */
    public static function tools(EventAccess $access): array
    {
        return array_map(static fn (EventAccessTool $line): string => $line->tool->name.($line->instructorFirst ? ' (waits for an instructor)' : ' (on the pass alone)'), $access->tools);
    }

    /**
     * The window around each meeting: "From 15 minutes before each meeting to 15 minutes after it ends".
     *
     * @param  EventAccess  $access  The event's access, as the server answered it.
     */
    public static function window(EventAccess $access): string
    {
        return 'From '.self::minutes($access->startsBeforeSeconds).' before each meeting to '.self::minutes($access->endsAfterSeconds).' after it ends';
    }

    /**
     * Whether outside doors wait for an instructor, in words.
     *
     * @param  bool  $wait  Whether they wait, as the server answered it.
     */
    public static function outsideDoors(bool $wait): string
    {
        return $wait ? 'Wait for an instructor' : 'Open on the pass alone';
    }

    /**
     * A scan's answer: "Allowed", or why it was refused in the access record's words.
     *
     * @param  AccessRecord  $record  The scan, as the server answered it.
     */
    public static function answer(AccessRecord $record): string
    {
        if ($record->allowed) {
            return 'Allowed';
        }
        $reason = AccessRecordWords::reason($record->reason);

        return $reason === '' ? 'Refused' : $reason;
    }

    /**
     * A number of seconds exactly, in minutes and seconds: "15 minutes", "1 minute 30 seconds", "30 seconds",
     * "0 minutes".
     *
     * @param  int  $seconds  The seconds, as the server answered them.
     */
    private static function minutes(int $seconds): string
    {
        $minutes = intdiv($seconds, self::MINUTE);
        $left = $seconds % self::MINUTE;
        $minuteWords = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        $secondWords = $left.($left === 1 ? ' second' : ' seconds');

        return match (true) {
            $left === 0 => $minuteWords,
            $minutes === 0 => $secondWords,
            default => $minuteWords.' '.$secondWords,
        };
    }
}
