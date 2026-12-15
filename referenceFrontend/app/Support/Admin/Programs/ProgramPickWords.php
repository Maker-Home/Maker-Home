<?php

declare(strict_types=1);

namespace App\Support\Admin\Programs;

use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\Support\Admin\SystemWords;

/**
 * The words a row of the field Program says of a program (docs/design.md EVT-1;
 * App\Http\Controllers\Admin\Picks\SearchPrograms): its type, and the line that tells two alike apart, its
 * next session and, for a class, how many instructors it has; and the words of the row New program….
 */
final readonly class ProgramPickWords
{
    /** The name of the last row, which unfolds a new program's fields. */
    public const string NEW_PROGRAM = 'New program…';

    /** The line under it. */
    public const string NEW_PROGRAM_DETAIL = 'Make an event program here, with this session as its first';

    /**
     * A program's type, Class or Event.
     *
     * @param  Program  $program  The program, as listPrograms answered it.
     */
    public static function type(Program $program): string
    {
        return $program->type === ProgramType::Event ? 'Event' : 'Class';
    }

    /**
     * Its next session's day, or that nothing is scheduled, and for a class its count of instructors.
     *
     * @param  Program  $program  The program, as listPrograms answered it.
     * @param  \DateTimeZone  $zone  The organization's zone, where its day falls.
     */
    public static function detail(Program $program, \DateTimeZone $zone): string
    {
        $next = $program->nextSession === null ? 'Nothing scheduled' : 'Next '.$program->nextSession->startsAt->setTimezone($zone)->format('D j M');
        $count = $program->instructorCount;

        return $count === null ? $next : $next.' · '.SystemWords::count($count, 'instructor', 'instructors');
    }
}
