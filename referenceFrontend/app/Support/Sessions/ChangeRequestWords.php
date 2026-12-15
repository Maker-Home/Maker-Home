<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\SessionChangeRequestState;
use App\ApiClient\SessionChangeRequestType;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * The words of a request to move or cancel a class (docs/design.md EVT-11), as the instructor's card, the
 * Classes you teach, a session's admin page, the request's own page and the list say them. A type or a state
 * a newer server sends that this frontend does not know has no words, and the page then says nothing of it.
 */
final class ChangeRequestWords
{
    /**
     * The type as a case of the client's enum; null for a value this frontend does not know.
     *
     * @param  SessionChangeRequestType|string  $type  The type, as the server answered it.
     */
    public static function typeOf(SessionChangeRequestType|string $type): ?SessionChangeRequestType
    {
        return $type instanceof SessionChangeRequestType ? $type : SessionChangeRequestType::tryFrom($type);
    }

    /**
     * The verb of what is asked: "move" or "cancel".
     *
     * @param  SessionChangeRequestType|string  $type  The type.
     */
    public static function verb(SessionChangeRequestType|string $type): ?string
    {
        return match (self::typeOf($type)) {
            SessionChangeRequestType::Move => 'move',
            SessionChangeRequestType::Cancel => 'cancel',
            null => null,
        };
    }

    /**
     * The notice on the instructor's card: "You asked to move this class."
     *
     * @param  SessionChangeRequestType|string  $type  The type.
     */
    public static function yours(SessionChangeRequestType|string $type): ?string
    {
        $verb = self::verb($type);

        return $verb === null ? null : 'You asked to '.$verb.' this class.';
    }

    /**
     * The line on a session's admin page: "An instructor asked to move this class."
     *
     * @param  SessionChangeRequestType|string  $type  The type.
     */
    public static function anInstructors(SessionChangeRequestType|string $type): ?string
    {
        $verb = self::verb($type);

        return $verb === null ? null : 'An instructor asked to '.$verb.' this class.';
    }

    /**
     * The mark on Classes you teach: "Move requested" or "Cancel requested".
     *
     * @param  SessionChangeRequestType|string  $type  The type.
     */
    public static function mark(SessionChangeRequestType|string $type): ?string
    {
        return match (self::typeOf($type)) {
            SessionChangeRequestType::Move => 'Move requested',
            SessionChangeRequestType::Cancel => 'Cancel requested',
            null => null,
        };
    }

    /**
     * A state as a page shows it: Pending, Approved, Declined or Withdrawn.
     *
     * @param  SessionChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function state(SessionChangeRequestState|string $state): string
    {
        $known = $state instanceof SessionChangeRequestState ? $state : SessionChangeRequestState::tryFrom($state);

        return match ($known) {
            SessionChangeRequestState::Pending => 'Pending',
            SessionChangeRequestState::Approved => 'Approved',
            SessionChangeRequestState::Declined => 'Declined',
            SessionChangeRequestState::Withdrawn => 'Withdrawn',
            null => Words::of($state),
        };
    }

    /**
     * The tone of a decided request: success where it was approved, danger where it was declined, neutral
     * for the rest.
     *
     * @param  SessionChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function stateTone(SessionChangeRequestState|string $state): Tone
    {
        return match ($state) {
            SessionChangeRequestState::Approved => Tone::Success,
            SessionChangeRequestState::Declined => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * Whether a request still waits for an admin.
     *
     * @param  SessionChangeRequestState|string  $state  The state, as the server answered it.
     */
    public static function pending(SessionChangeRequestState|string $state): bool
    {
        return $state === SessionChangeRequestState::Pending;
    }
}
