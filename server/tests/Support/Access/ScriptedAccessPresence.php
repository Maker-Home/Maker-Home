<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessPresence;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;

/**
 * Presence for a unit test of the decider: those of the people asked about whom the test named were
 * present, wherever and whenever; each question is kept.
 */
final class ScriptedAccessPresence implements AccessPresence
{
    /** @var list<Person> Who was present. */
    public array $present = [];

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
    public function presentAmong(array $people, Tool|Area $place, int $seconds, \DateTimeImmutable $at): array
    {
        $this->questions[] = ['place' => $place, 'seconds' => $seconds, 'at' => $at];

        return array_values(array_filter($people, fn (Person $person): bool => in_array($person, $this->present, true)));
    }
}
