<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccessRecord;
use App\ApiClient\AreaSummary;
use App\ApiClient\EventAccess;
use App\ApiClient\EventAccessTool;

/**
 * What an event's Access card, its form and its Access log say (docs/design.md EVT-34, EVT-37): the doors
 * and tools a registration opens, each by the name the server gives it, the window around each meeting,
 * whether outside doors wait for an instructor, and of each scan of a pass, its answer. Every value comes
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

    /** Why Edit access cannot be pressed on a canceled event. */
    public const string CANCELED = 'You can\'t change a canceled class\'s access.';

    /** What the course form says under its Access fields: a change of the course reaches no class made. */
    public const string COURSE_KEEPS = 'Classes already scheduled keep the access they have.';

    /** What a list says under it where it draws a retired place still set. */
    public const string RETIRED_HINT = 'Untick a retired place to save.';

    /** What follows the name of a retired place still set. */
    public const string RETIRED_MARK = '(retired)';

    /** What the Access log says with no scan. */
    public const string NO_SCANS = 'Nobody has scanned in for this class yet.';

    /** What the Access log says where the server asks the admin to confirm it is them first. */
    public const string CONFIRM_FIRST = 'Confirm it is you to see who came in.';

    /** Seconds in a minute: the window is typed and shown in minutes. */
    public const int MINUTE = 60;

    /**
     * The doors, the areas by name in the server's order, or "None".
     *
     * @param  EventAccess  $access  The event's access, as the server answered it.
     */
    public static function doors(EventAccess $access): string
    {
        $names = array_map(static fn (AreaSummary $area): string => $area->name, $access->areas);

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
