<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

/**
 * Who may teach a program, as the programs part answers it to the events part (docs/design.md CERT-11,
 * EVT-11): the people who hold the certification the program names for its teachers, current or due for
 * renewal, worked out each time and stored nowhere (P6). A session's instructors are chosen from them. Of
 * them, those active for the program are the ones told that it needs a teacher.
 */
interface ProgramInstructorList
{
    /**
     * Which of some people are on a program's list of instructors today. A program that names no
     * certification for its teachers has nobody on it.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those on it, each once.
     */
    public function listInstructors(int $programKey, array $personKeys): array;

    /**
     * The people on a program's list of instructors today, by the rule {@see self::listInstructors()} asks
     * of some people, who are active for it (CERT-11), found in one statement: those told that the program
     * or a session of it needs a teacher (EVT-18). A program that names no certification for its teachers has
     * nobody on it.
     *
     * @param  int  $programKey  The program's row key.
     * @return list<int> The people's row keys, each once, in the order they were added to the list.
     */
    public function listActiveInstructors(int $programKey): array;

    /**
     * The programs a person is on the list of instructors of and may schedule a class of (EVT-11): those
     * not retired, by name then by when they were made, found in one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int> The programs' row keys.
     */
    public function listSchedulablePrograms(int $personKey): array;

    /**
     * The programs, retired ones included, on whose list of instructors a person is today, by the rule
     * {@see self::listInstructors()} asks of one program, found in one statement: the permission function
     * reads it once for a caller, so a page of programs costs the same however many of them they teach.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int> The programs' row keys, each once.
     */
    public function listPrograms(int $personKey): array;

    /**
     * Whether {@see self::listSchedulablePrograms()} would name any program, asked in one statement: the read of who is
     * calling asks it, so the member's menu offers Teaching to a person who teaches no class yet.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function hasSchedulableProgram(int $personKey): bool;
}
