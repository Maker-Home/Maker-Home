<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessPresence;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\Presence;

/**
 * Presence for a unit test of the decider: those of the people asked about whom the test named were
 * present, wherever and whenever, and asked of anyone, all of them; each question is kept.
 */
final class ScriptedAccessPresence implements AccessPresence
{
    /** @var list<Person> Who was present. */
    public array $present = [];

    /** @var array<int, \DateTimeImmutable> When some of them were last present, by row key; the moment asked for the rest. */
    public array $lastAt = [];

    /** @var list<array{place: Tool|Area, seconds: int, at: \DateTimeImmutable}> Each question, in order. */
    public array $questions = [];

    /**
     * Which of the people the test named.
     *
     * @param  list<Person>  $people  The people asked about.
     * @param  Tool|Area  $place  The place, kept.
     * @param  int  $seconds  The seconds, kept.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     * @return list<Person>
     */
    #[\Override]
    public function listPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        $this->questions[] = ['place' => $place, 'seconds' => $seconds, 'at' => $at];

        return array_values(array_filter($people, fn (Person $person): bool => in_array($person, $this->present, true)));
    }

    /**
     * Those of the people the test named, each last present when the test said, or at the moment asked.
     *
     * @param  list<Person>  $people  The people asked about.
     * @param  Tool|Area  $place  The place, kept.
     * @param  int  $seconds  The seconds, kept.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     * @return array<int, \DateTimeImmutable>
     */
    #[\Override]
    public function listLastPresent(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        $this->questions[] = ['place' => $place, 'seconds' => $seconds, 'at' => $at];
        $last = [];
        foreach ($people as $person) {
            if (in_array($person, $this->present, true)) {
                $last[$person->id] = $this->lastAt[$person->id] ?? $at;
            }
        }

        return $last;
    }

    /**
     * Everyone the test named, each last checked at the moment asked.
     *
     * @param  Area  $area  The area, kept.
     * @param  int  $seconds  The seconds, kept.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     * @return list<Presence>
     */
    #[\Override]
    public function listEveryonePresent(Area $area, int $seconds, \DateTimeImmutable $at): array
    {
        $this->questions[] = ['place' => $area, 'seconds' => $seconds, 'at' => $at];

        return array_map(static fn (Person $person): Presence => new Presence($person, $at), $this->present);
    }
}
