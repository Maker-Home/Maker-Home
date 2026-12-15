<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\Sessions\Session;

/**
 * How long each instructor of a class taught it (docs/design.md INS-2, INS-4), as the class times part
 * answers it to the instructor pay part: the stop recorded or else the scheduled end, less the start
 * recorded or else the scheduled start, never below nothing. A time not recorded, as at every class that
 * is not timed, is the scheduled one.
 * While the class times' migration is pending, every time is the scheduled one.
 */
interface TaughtTimes
{
    /**
     * The seconds each of some people taught a class.
     *
     * @param  Session  $session  The class.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, int> By the people's row keys, every one given among them.
     */
    public function getSecondsTaught(Session $session, array $personKeys): array;

    /**
     * The seconds each of some people taught each of some classes, as {@see getSecondsTaught()} answers for
     * one, in a fixed number of statements however many classes and people.
     *
     * @param  array<int, list<int>>  $personKeys  The people of each class, by the classes' row keys.
     * @return array<int, array<int, int>> By the classes' row keys, then by the people's, every one given.
     */
    public function getSecondsTaughtByClass(array $personKeys): array;

    /**
     * Of some classes and the people who teach each, those whose start or whose stop at it was not
     * recorded, in a fixed number of statements. While the class times' migration is pending, none is
     * recorded.
     *
     * @param  array<int, list<int>>  $personKeys  The people of each class, by the classes' row keys.
     * @return array<int, list<int>> By the classes' row keys, the people given with a time not recorded; a class whose people recorded both is left out.
     */
    public function listNotRecordedByClass(array $personKeys): array;
}
