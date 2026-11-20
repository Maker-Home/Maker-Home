<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ToolSession;
use App\ApiClient\ToolSessionEndReason;
use App\ApiClient\ToolSessionMode;

/**
 * What the pages say of a tool's sessions (docs/design.md ACC-9): how long one ran, how a tool's sessions
 * run, and how one ended, each worked out from what the API answered, deciding nothing.
 */
final readonly class ToolSessionWords
{
    /** The fewest minutes the tool's form takes for a session's time limit. */
    public const int LEAST_MINUTES = 1;

    /** The most minutes the tool's form takes for a session's time limit. */
    public const int MOST_MINUTES = 1440;

    /** The minutes a new tool's form starts at. */
    public const int NEW_MINUTES = 240;

    /** What a length below a minute reads. */
    private const string UNDER_A_MINUTE = 'Under 1 min';

    /**
     * A length in hours and minutes, the minutes counted whole: `1 h 30 min`, `4 h`, `30 min`, or
     * `Under 1 min` below a minute.
     *
     * @param  int  $seconds  The length in whole seconds.
     */
    public static function length(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes === 0) {
            return self::UNDER_A_MINUTE;
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => $rest.' min',
            $rest === 0 => $hours.' h',
            default => $hours.' h '.$rest.' min',
        };
    }

    /**
     * How a tool's sessions run, in words: "On and off, up to 4 h" or "On only, 30 min".
     *
     * @param  ToolSessionMode|string  $mode  How they run, as a case of the client's enum or as the text the API sent.
     * @param  int  $seconds  How long one runs, in seconds.
     */
    public static function setting(ToolSessionMode|string $mode, int $seconds): string
    {
        return match ($mode) {
            ToolSessionMode::OnAndOff => 'On and off, up to '.self::length($seconds),
            ToolSessionMode::OnOnly => 'On only, '.self::length($seconds),
            default => Words::of($mode).', '.self::length($seconds),
        };
    }

    /**
     * How a session ended, in words: Done, Scanned off, Time up, Idle, Stopped, or "Time up (not
     * reported)" where its time ran out and no end was heard; empty while it is open.
     *
     * @param  ToolSession  $session  The session, as the API gave it.
     */
    public static function ending(ToolSession $session): string
    {
        $reason = $session->endReason;

        return match (true) {
            $reason === null => '',
            $reason === ToolSessionEndReason::Done => 'Done',
            $reason === ToolSessionEndReason::ScannedOff => 'Scanned off',
            $reason === ToolSessionEndReason::TimeUp => $session->endReported ? 'Time up' : 'Time up (not reported)',
            $reason === ToolSessionEndReason::Idle => 'Idle',
            $reason === ToolSessionEndReason::Stopped => 'Stopped',
            default => Words::of($reason),
        };
    }
}
