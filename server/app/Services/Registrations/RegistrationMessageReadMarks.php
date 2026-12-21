<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\WorkingStore;
use App\Services\Sessions\SessionDays;
use App\Support\PublicId;

/**
 * How far each person has read each registration's thread (docs/design.md EVT-46): the working table
 * `registration_message_read_marks`, and the one way it is written. A row names the registration and the person
 * by their row keys and holds the moment up to which they read the thread; a mark set again moves that moment to
 * now. Which messages are unread to a person is worked out from it at each read
 * ({@see RegistrationMessages::countsOf()}), and never stored.
 */
final readonly class RegistrationMessageReadMarks
{
    /** How a moment is written. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private WorkingStore $store,
        private SessionDays $days,
    ) {}

    /**
     * Mark every message of a registration's thread written up to now as read by a person.
     *
     * @param  Registration  $registration  The registration.
     * @param  int  $personKey  The person's row key.
     */
    public function mark(Registration $registration, int $personKey): void
    {
        $this->store->statement(
            WorkingTable::RegistrationMessageReadMarks,
            'INSERT INTO registration_message_read_marks (registration_id, person_id, read_at) VALUES (?, ?, ?) '
            .'ON CONFLICT (registration_id, person_id) DO UPDATE SET read_at = GREATEST(registration_message_read_marks.read_at, excluded.read_at)',
            [$registration->id, $personKey, $this->days->now()->format(self::MOMENT)],
        );
    }

    /**
     * Mark a registration's thread read by the person a call names, by their public id; a call that names no
     * person, as an integration key's alone, marks nothing.
     *
     * @param  Registration  $registration  The registration.
     * @param  ?PublicId  $personId  The person's public id; null for none.
     */
    public function markFor(Registration $registration, ?PublicId $personId): void
    {
        $person = $personId === null ? null : Person::query()->where('public_id', $personId->value)->value('id');
        if (is_int($person)) {
            $this->mark($registration, $person);
        }
    }

    /**
     * Move a merged person's marks to the person kept; a thread both have a mark on keeps the later of the two.
     *
     * @param  int  $fromKey  The row key of the person merged.
     * @param  int  $toKey  The row key of the person kept.
     */
    public function movePerson(int $fromKey, int $toKey): void
    {
        $this->store->statement(
            WorkingTable::RegistrationMessageReadMarks,
            'UPDATE registration_message_read_marks kept SET read_at = GREATEST(kept.read_at, merged.read_at) FROM registration_message_read_marks merged '
            .'WHERE kept.person_id = ? AND merged.person_id = ? AND merged.registration_id = kept.registration_id',
            [$toKey, $fromKey],
        );
        $this->store->statement(
            WorkingTable::RegistrationMessageReadMarks,
            'DELETE FROM registration_message_read_marks WHERE person_id = ? AND registration_id IN (SELECT registration_id FROM registration_message_read_marks WHERE person_id = ?)',
            [$fromKey, $toKey],
        );
        $this->store->statement(WorkingTable::RegistrationMessageReadMarks, 'UPDATE registration_message_read_marks SET person_id = ? WHERE person_id = ?', [$toKey, $fromKey]);
    }
}
