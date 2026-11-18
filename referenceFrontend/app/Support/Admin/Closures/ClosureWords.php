<?php

declare(strict_types=1);

namespace App\Support\Admin\Closures;

use App\ApiClient\ClosureEventAction;
use App\ApiClient\ClosureState;
use App\Support\Admin\Words;

/**
 * The words the closures' pages draw for a closure's status and for each event's choice
 * (docs/design.md EVT-27), and the counted lines of the check before a closure is declared.
 */
final class ClosureWords
{
    /** The line under each announcement. */
    public const string SENT_TO = 'Sent to every member by email, direct message and text.';

    /** The three choices for an event, by value, in the order drawn. */
    public const array CHOICES = [
        ClosureDraft::KEEP => 'Keep',
        ClosureEventAction::Cancel->value => 'Cancel',
        ClosureEventAction::AskInstructor->value => 'Ask the instructor',
    ];

    /** The three buttons that set every row, by the choice each sets. */
    public const array ALL = [
        ClosureDraft::KEEP => 'Keep all',
        ClosureEventAction::Cancel->value => 'Cancel all',
        ClosureEventAction::AskInstructor->value => 'Ask all instructors',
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
     * The kit's colour for a status's badge.
     *
     * @param  ClosureState|string  $state  The state the API answered.
     */
    public static function stateBadge(ClosureState|string $state): string
    {
        return match ($state) {
            ClosureState::Declared => 'bg-danger-lt',
            ClosureState::Lifted => 'bg-success-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * The line that counts the events canceled and their registrations.
     *
     * @param  int  $events  How many events are canceled.
     * @param  int  $registrations  How many registrations they have.
     */
    public static function canceled(int $events, int $registrations): string
    {
        return self::count($events, 'event', 'events').' canceled, '.self::count($registrations, 'registration', 'registrations').' canceled and refunded where owed';
    }

    /**
     * The line that counts the events whose instructors are asked.
     *
     * @param  int  $events  How many.
     */
    public static function asked(int $events): string
    {
        return 'The instructors of '.self::count($events, 'event', 'events').' are asked to decide';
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
