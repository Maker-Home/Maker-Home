<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessPresence;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\Presence;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Who is present at a place, read from the access record (docs/design.md HW-10, AGE-5, EVT-34, ACC-13, P6):
 * a person is present at an area while an allowed check of theirs at it, or at an area or a tool inside it
 * however deep, is no older than the seconds asked; at a tool, while one at that tool is. A refused check
 * never counts. What is inside an area is read as the areas are nested when asked. Each question is one
 * statement however deep the areas go and however many people are asked about or found, and it writes
 * nothing. Every question is built from one query ({@see self::presence()}), so they never part.
 */
final readonly class AccessRecordPresence implements AccessPresence
{
    /** How a moment is given to the database: to the microsecond, with its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /** The column a person's last check is read into beside their row. */
    private const string LAST_CHECK_AT = 'presence_last_check_at';

    /**
     * @param  ConnectionResolverInterface  $connections  Reads the records. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Which of some people were present at a tool or an area within a number of seconds up to a moment.
     *
     * @param  list<Person>  $people  The people asked about, saved.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<Person> Those of the people who were present, in the order given.
     *
     * @throws \InvalidArgumentException For a negative number of seconds.
     */
    #[\Override]
    public function listPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        $present = $this->listLastPresent($people, $place, $seconds, $at);

        return array_values(array_filter($people, static fn (Person $person): bool => isset($present[$person->id])));
    }

    /**
     * The last moment each of some people was present at a tool or an area within a number of seconds up to
     * a moment.
     *
     * @param  list<Person>  $people  The people asked about, saved.
     * @param  Tool|Area  $place  The tool or the area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, \DateTimeImmutable> By the person's row key; one not present is left out.
     *
     * @throws \InvalidArgumentException For a negative number of seconds.
     */
    #[\Override]
    public function listLastPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        self::checked($seconds);
        if ($people === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people)));
        [$with, $select, $bindings] = $this->presence($place, $seconds, $at, $keys);
        $present = [];
        foreach ($this->connections->connection()->select($with.$select, $bindings) as $row) {
            /** @var object{person: int|string, last_check_at: string} $row */
            $present[(int) $row->person] = new \DateTimeImmutable($row->last_check_at);
        }

        return $present;
    }

    /**
     * Everyone present at an area within a number of seconds up to a moment, each once, with the moment of
     * their last such check.
     *
     * @param  Area  $area  The area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<Presence> In the order of the people's row keys.
     *
     * @throws \InvalidArgumentException For a negative number of seconds.
     */
    #[\Override]
    public function listEveryonePresent(Area $area, int $seconds, \DateTimeImmutable $at): array
    {
        self::checked($seconds);
        [$with, $select, $bindings] = $this->presence($area, $seconds, $at, null);
        $rows = Person::query()->fromQuery(
            $with.'SELECT people.*, presence.last_check_at AS '.self::LAST_CHECK_AT.' FROM people JOIN ('.$select.') presence ON presence.person = people.id ORDER BY people.id',
            $bindings,
        );
        $presences = [];
        foreach ($rows as $person) {
            $last = $person->getAttribute(self::LAST_CHECK_AT);
            if (! is_string($last)) {
                throw new \LogicException('A person present has a last check.');
            }
            // The moment is the record's, not the person's: it leaves the row before the row is handed on.
            $person->offsetUnset(self::LAST_CHECK_AT);
            $person->syncOriginal();
            $presences[] = new Presence($person, new \DateTimeImmutable($last));
        }

        return $presences;
    }

    /**
     * The one query of presence: each person with an allowed check made with start at the place within the
     * window, with the moment of their last such check, as the columns `person` and `last_check_at`. An ask
     * acted on nothing, so it is never presence (ACC-14).
     *
     * Every record is of a check the server answered as it was made. When a reader reports an entry from a
     * time it was offline (ACC-11), that entry must be left out here: it never counts as presence.
     *
     * @param  Tool|Area  $place  The tool or the area.
     * @param  int  $seconds  How long before the moment a check still counts, from 0.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $personKeys  Only these people, by their row keys, at least one; null for anyone.
     * @return array{0: string, 1: string, 2: list<int|string>} The statement's opening `WITH` clause, empty
     *                                                          at a tool; the select; and the bindings of both, in order.
     */
    private function presence(Tool|Area $place, int $seconds, \DateTimeImmutable $at, ?array $personKeys): array
    {
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $window = [$utc->modify('-'.$seconds.' seconds')->format(self::MOMENT), $utc->format(self::MOMENT)];
        $people = $personKeys === null ? '' : ' AND r.person_id IN ('.implode(', ', array_fill(0, count($personKeys), '?')).')';
        if ($place instanceof Tool) {
            $with = '';
            $where = 'r.tool_id = ?';
            $withBindings = [];
            $placeBindings = [$place->id];
        } else {
            $with = 'WITH RECURSIVE inside(id) AS (SELECT CAST(? AS bigint) UNION SELECT a.id FROM areas a JOIN inside ON a.parent_id = inside.id) ';
            $where = '(r.area_id IN (SELECT id FROM inside) OR r.tool_id IN (SELECT t.id FROM tools t WHERE t.area_id IN (SELECT id FROM inside)))';
            $withBindings = [$place->id];
            $placeBindings = [];
        }

        return [
            $with,
            "SELECT r.person_id AS person, MAX(r.checked_at) AS last_check_at FROM access_records r WHERE r.allowed AND r.action = 'start' AND r.person_id IS NOT NULL{$people} AND r.checked_at >= ? AND r.checked_at <= ? AND {$where} GROUP BY r.person_id",
            [...$withBindings, ...($personKeys ?? []), ...$window, ...$placeBindings],
        ];
    }

    /**
     * Refuse a negative number of seconds.
     *
     * @param  int  $seconds  The seconds asked.
     *
     * @throws \InvalidArgumentException For a negative number.
     */
    private static function checked(int $seconds): void
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('Presence is asked over no seconds or more.');
        }
    }
}
