<?php

declare(strict_types=1);

namespace App\Contracts\Programs;

use App\Support\Programs\StudentSet;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whom a program's instructors see, as the programs part answers it (docs/design.md EVT-1, PRM-15): the one
 * place that says who a student is. A person is a student of an instructor through a program when they are
 * registered for a session of it that the instructor teaches now, as the session's roster gives them; or when
 * the program's roster scope is `notCompleted`, the instructor is on its list of instructors, and the person
 * is a member in good standing who does not hold, counting now, every certification the program grants. A
 * program that grants none reads as `registered`. Worked out at each call and stored nowhere (P6); whether
 * the relationship `student` counts for a caller is the permission function's, which asks this.
 */
interface ProgramStudents
{
    /**
     * The students of an instructor, through one program or through any, for a list to keep to.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  ?int  $programKey  The program; null for every program.
     */
    public function getStudents(int $instructorKey, ?int $programKey = null): StudentSet;

    /**
     * Which of some people are students of an instructor, through one program or through any, in a fixed
     * number of statements however many are asked about.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?int  $programKey  The program; null for every program.
     * @return list<int> The row keys of those who are, each once.
     */
    public function listStudents(int $instructorKey, array $personKeys, ?int $programKey = null): array;

    /**
     * The people registered for a session of a program, for a query of people to keep to: every registration
     * not canceled, of any session of it, past or coming.
     *
     * @param  int  $programKey  The program.
     * @return QueryBuilder The people's row keys (`registrations.person_id`).
     */
    public function queryRegistered(int $programKey): QueryBuilder;

    /**
     * The people who have completed a program, for a query of people to keep to: those who hold, counting
     * now, every certification it grants not deleted. Completing is holding what it grants, so nobody has
     * completed a program that grants none.
     *
     * @param  int  $programKey  The program.
     * @return QueryBuilder The people's row keys (`people.id`).
     */
    public function queryCompleted(int $programKey): QueryBuilder;

    /**
     * Which of some people have completed a program, as {@see self::queryCompleted()} says, in at most two
     * statements for them all.
     *
     * @param  int  $programKey  The program.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, bool> By the person's row key.
     */
    public function listCompleted(int $programKey, array $personKeys): array;
}
