<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

/**
 * The page a change of a registration's option, its pricing level, was opened from (docs/design.md EVT-44,
 * W-134), which it goes back to: a person's registrations, an admin's list of who is registered for an
 * event, or an instructor's card of a class. It is carried in the query of the form's page and in the form.
 */
enum OptionChangePlace: string
{
    /** The field that carries it. */
    public const string FIELD = 'from';

    /** The field that carries the event, for the pages of an event. */
    public const string EVENT = 'eventId';

    /** A person's page of their registrations. */
    case Registrations = 'registrations';

    /** An admin's page of an event's registrations. */
    case Admin = 'admin';

    /** An instructor's card of a class. */
    case Teaching = 'teaching';

    /**
     * Whether a dearer option is paid by the person on their own phone, from a code, and not at a checkout
     * here: where an admin or an instructor changes it for them.
     */
    public function paidByCode(): bool
    {
        return $this !== self::Registrations;
    }

    /**
     * The route of the page it goes back to, and its parameters.
     *
     * @param  string  $eventId  The registration's event.
     * @return array{0: string, 1: array<string, string>}
     */
    public function back(string $eventId): array
    {
        return match ($this) {
            self::Registrations => ['portal.registrations', []],
            self::Admin => ['admin.events.show', ['eventId' => $eventId]],
            self::Teaching => ['portal.teaching.class', ['eventId' => $eventId]],
        };
    }
}
