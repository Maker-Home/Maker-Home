<?php

declare(strict_types=1);

namespace App\Support\Admin\Closures;

use App\ApiClient\ClosureSessionAction;
use App\ApiClient\ClosureState;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * The words the closures' pages draw for a closure's status and for each session's choice
 * (docs/design.md EVT-27), the counted lines of the check before a closure is declared, the titles its
 * announcements are filled with, and what a button says for a person who may declare a closure and may
 * not post announcements.
 */
final class ClosureWords
{
    /** What Declare and Lift say for a person who may declare a closure and may not post announcements. */
    public const string NEEDS_ANNOUNCEMENTS = 'You need permission to post announcements.';

    /** The title a reopening announcement is filled with. */
    public const string REOPENING_TITLE = 'Open again';

    /** The three choices for a session, by value, in the order drawn. */
    public const array CHOICES = [
        ClosureDraft::KEEP => 'Keep',
        ClosureSessionAction::Cancel->value => 'Cancel',
        ClosureSessionAction::AskInstructor->value => 'Ask the instructor',
    ];

    /** The three buttons that set every row, by the choice each sets. */
    public const array ALL = [
        ClosureDraft::KEEP => 'Keep all',
        ClosureSessionAction::Cancel->value => 'Cancel all',
        ClosureSessionAction::AskInstructor->value => 'Ask all instructors',
    ];

    /**
     * A closure's status, as its badge says it.
     *
     * @param  ClosureState|string  $state  The state the API answered.
     */
    public static function state(ClosureState|string $state): string
    {
        return match ($state) {
            ClosureState::Declared => 'Declared',
            ClosureState::Ended => 'Ended',
            ClosureState::Lifted => 'Lifted',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a status.
     *
     * @param  ClosureState|string  $state  The state the API answered.
     */
    public static function stateTone(ClosureState|string $state): Tone
    {
        return match ($state) {
            ClosureState::Declared => Tone::Danger,
            ClosureState::Lifted => Tone::Success,
            default => Tone::Neutral,
        };
    }

    /**
     * The title a closure's announcement is filled with.
     *
     * @param  string  $from  When the closure starts, as a page shows it.
     * @param  string  $until  When it ends, as a page shows it.
     */
    public static function closedTitle(string $from, string $until): string
    {
        return 'Closed from '.$from.' until '.$until;
    }

    /**
     * The line that counts the sessions canceled and their registrations.
     *
     * @param  int  $sessions  How many sessions are canceled.
     * @param  int  $registrations  How many registrations they have.
     */
    public static function canceled(int $sessions, int $registrations): string
    {
        return self::count($sessions, 'session', 'sessions').' canceled, '.self::count($registrations, 'registration', 'registrations').' canceled and refunded where owed';
    }

    /**
     * The line that counts the sessions whose instructors are asked.
     *
     * @param  int  $sessions  How many.
     */
    public static function asked(int $sessions): string
    {
        return 'The instructors of '.self::count($sessions, 'session', 'sessions').' are asked to decide';
    }

    /**
     * A number with its noun.
     *
     * @param  int  $number  The number.
     * @param  string  $one  The noun for one.
     * @param  string  $many  The noun for any other number.
     */
    private static function count(int $number, string $one, string $many): string
    {
        return $number.' '.($number === 1 ? $one : $many);
    }
}
