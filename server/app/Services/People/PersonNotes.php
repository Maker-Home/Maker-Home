<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Http\Requests\People\SetPersonNoteRequest;
use App\Models\People\Person;
use App\Models\People\PersonNote;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Admins' notes on people (docs/design.md ADM-2), the one place they are read and written. A person has one
 * note at most. A note is set whole under a lock on the person's row, the lock its If-Match check takes too,
 * and every change is audited through the record's path; a note set to the text it holds writes nothing.
 */
final readonly class PersonNotes
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * The person's note; null where none was ever written.
     *
     * @param  Person  $person  The person.
     */
    public function of(Person $person): ?PersonNote
    {
        return PersonNote::query()->where('person_id', $person->id)->first();
    }

    /**
     * Set the person's note whole, in place of the one before.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $text  The note, as typed; null for none, which removes the one kept.
     * @return PersonNote|Refusal|null The note as now kept, null where the person has none; a refusal with code
     *                                 `notFound` where the person was merged into another while the call waited
     *                                 for the lock (MEM-14).
     */
    public function set(Person $person, ?string $text): PersonNote|Refusal|null
    {
        return $this->connections->connection()->transaction(static function () use ($person, $text): PersonNote|Refusal|null {
            if (Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() === null) {
                return StandardRefusals::notFound();
            }
            $note = PersonNote::query()->where('person_id', $person->id)->lockForUpdate()->first();
            if ($text === null) {
                $note?->delete();

                return null;
            }
            $note ??= new PersonNote(['person_id' => $person->id]);
            $note->text = $text;
            if (! $note->exists || $note->isDirty()) {
                $note->save();
            }

            return $note;
        });
    }

    /**
     * Move the note of a person merged away to the person kept, inside a merge's transaction (MEM-14): where
     * the kept person has a note too, the merged person's text is added under theirs, after a blank line, and
     * the merged person's row is removed; otherwise the row moves. The joined note is held to the longest note
     * a person may have: the older of the two is cut at its end, marked "…" ({@see self::joined()}).
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function moveForMerge(Person $from, Person $to): void
    {
        $merged = PersonNote::query()->where('person_id', $from->id)->lockForUpdate()->first();
        if ($merged === null) {
            return;
        }
        $kept = PersonNote::query()->where('person_id', $to->id)->lockForUpdate()->first();
        if ($kept === null) {
            $merged->person_id = $to->id;
            $merged->save();

            return;
        }
        $keptIsOlder = $kept->updated_at <= $merged->updated_at;
        $kept->text = self::joined($kept->text, $merged->text, $keptIsOlder);
        $kept->save();
        $merged->delete();
    }

    /**
     * Two notes joined, the first above the second after a blank line, held to the longest note a person may
     * have ({@see SetPersonNoteRequest::MOST_CHARACTERS}): where they would pass it, the older note is cut at its
     * end, marked "…", so the newer stays whole; where the newer alone leaves no room, it stands alone.
     *
     * @param  string  $first  The note that stands first, the kept person's.
     * @param  string  $second  The note that stands second, the merged person's.
     * @param  bool  $firstIsOlder  Whether the first was changed last before the second.
     */
    private static function joined(string $first, string $second, bool $firstIsOlder): string
    {
        $limit = SetPersonNoteRequest::MOST_CHARACTERS;
        $separator = "\n\n";
        if (mb_strlen($first) + mb_strlen($separator) + mb_strlen($second) <= $limit) {
            return $first.$separator.$second;
        }
        [$older, $newer] = $firstIsOlder ? [$first, $second] : [$second, $first];
        $room = $limit - mb_strlen($newer) - mb_strlen($separator);
        if ($room < 2) {
            return $newer;
        }
        $cut = mb_substr($older, 0, $room - 1).'…';

        return $firstIsOlder ? $cut.$separator.$newer : $newer.$separator.$cut;
    }
}
