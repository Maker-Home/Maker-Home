<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\EventChangeRequestState;
use App\ApiClient\EventChangeRequestType;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * The words of a request to move or cancel a class (docs/design.md EVT-11), as the instructor's card, the
 * Classes you teach, an event's admin page, the request's own page and the queue say them. A type or a state
 * a newer server sends that this frontend does not know has no words, and the page then says nothing of it.
 */
final class ChangeRequestWords
{
    /**
     * The type as a case of the client's enum; null for a value this frontend does not know.
     *
     * @param  EventChangeRequestType|string  $type  The type, as the server answered it.
     */
    public static function typeOf(EventChangeRequestType|string $type): ?EventChangeRequestType
    {
        return $type instanceof EventChangeRequestType ? $type : EventChangeRequestType::tryFrom($type);
    }

    /**
     * The verb of what is asked: "move" or "cancel".
     *
     * @param  EventChangeRequestType|string  $type  The type.
     */
    public static function verb(EventChangeRequestType|string $type): ?string
    {
        return match (self::typeOf($type)) {
            EventChangeRequestType::Move => 'move',
            EventChangeRequestType::Cancel => 'cancel',
            null => null,
        };
    }

    /**
     * The notice on the instructor's card: "You asked to move this class."
     *
     * @param  EventChangeRequestType|string  $type  The type.
     */
    public static function yours(EventChangeRequestType|string $type): ?string
    {
        $verb = self::verb($type);

        return $verb === null ? null : 'You asked to '.$verb.' this class.';
    }

    /**
     * The line on an event's admin page: "An instructor asked to move this class."
     *
     * @param  EventChangeRequestType|string  $type  The type.
     */
    public static function anInstructors(EventChangeRequestType|string $type): ?string
    {
        $verb = self::verb($type);

        return $verb === null ? null : 'An instructor asked to '.$verb.' this class.';
    }

    /**
     * The mark on Classes you teach: "Move requested" or "Cancel requested".
     *
     * @param  EventChangeRequestType|string  $type  The type.
     */
    public static function mark(EventChangeRequestType|string $type): ?string
    {
        return match (self::typeOf($type)) {
            EventChangeRequestType::Move => 'Move requested',
            EventChangeRequestType::Cancel => 'Cancel requested',
            null => null,
        };
    }

    /**
     * A state as a page shows it: Pending, Approved, Declined or Withdrawn.
     *
     * @param  EventChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function state(EventChangeRequestState|string $state): string
    {
        $known = $state instanceof EventChangeRequestState ? $state : EventChangeRequestState::tryFrom($state);

        return match ($known) {
            EventChangeRequestState::Pending => 'Pending',
            EventChangeRequestState::Approved => 'Approved',
            EventChangeRequestState::Declined => 'Declined',
            EventChangeRequestState::Withdrawn => 'Withdrawn',
            null => Words::of($state),
        };
    }

    /**
     * The tone of a decided request: success where it was approved, danger where it was declined, neutral
     * for the rest.
     *
     * @param  EventChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function stateTone(EventChangeRequestState|string $state): Tone
    {
        return match ($state) {
            EventChangeRequestState::Approved => Tone::Success,
            EventChangeRequestState::Declined => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * Whether a request still waits for an admin.
     *
     * @param  EventChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function pending(EventChangeRequestState|string $state): bool
    {
        return $state === EventChangeRequestState::Pending;
    }
}
