<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessPresence;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use Illuminate\Database\ConnectionInterface;

/**
 * Who is present at a place, read from the access record (docs/design.md HW-10, AGE-5, EVT-34, ACC-13, P6):
 * a person is present at an area while an allowed check of theirs at it, or at an area or a tool inside it
 * however deep, is no older than the seconds asked; at a tool, while one at that tool is. A refused check
 * never counts. What is inside an area is read as the areas are nested when asked. It is one statement
 * however deep the areas go and however many people are asked about, and it writes nothing.
 *
 * Every record is of a check the server answered as it was made. When a reader reports an entry from a
 * time it was offline (ACC-11), that entry must be left out here: it never counts as presence.
 */
final readonly class AccessRecordPresence implements AccessPresence
{
    /** How a moment is given to the database: to the microsecond, with its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionInterface  $database  Reads the records.
     */
    public function __construct(private ConnectionInterface $database) {}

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
    public function presentAmong(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('Presence is asked over no seconds or more.');
        }
        if ($people === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people)));
        $marks = implode(', ', array_fill(0, count($keys), '?'));
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $window = [$utc->modify('-'.$seconds.' seconds')->format(self::MOMENT), $utc->format(self::MOMENT)];
        $where = $place instanceof Tool
            ? ['r.tool_id = ?', [$place->id]]
            : ['(r.area_id IN (SELECT id FROM inside) OR r.tool_id IN (SELECT t.id FROM tools t WHERE t.area_id IN (SELECT id FROM inside)))', []];
        $rows = $this->database->select(
            ($place instanceof Area ? 'WITH RECURSIVE inside(id) AS (SELECT CAST(? AS bigint) UNION SELECT a.id FROM areas a JOIN inside ON a.parent_id = inside.id) ' : '')
            ."SELECT DISTINCT r.person_id AS person FROM access_records r WHERE r.allowed AND r.person_id IN ({$marks}) AND r.checked_at >= ? AND r.checked_at <= ? AND {$where[0]}",
            [...($place instanceof Area ? [$place->id] : []), ...$keys, ...$window, ...$where[1]],
        );
        $present = [];
        foreach ($rows as $row) {
            /** @var object{person: int|string} $row */
            $present[(int) $row->person] = true;
        }

        return array_values(array_filter($people, static fn (Person $person): bool => isset($present[$person->id])));
    }
}
