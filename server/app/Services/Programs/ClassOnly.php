<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\Refusal;

/**
 * What a class alone has (docs/design.md EVT-1): instructors from its list, a pay arrangement, time entries
 * and earnings, the certifications it grants and requires, completion and reviews. A program of type event
 * has none of those, and an operation on one of them for a session, or a session of one, is refused with
 * `notAClass`.
 */
final class ClassOnly
{
    /** What a person reads. */
    public const string WORDS = 'This program is an event, so it has no instructors, pay arrangement, certifications or reviews.';

    /**
     * The refusal of an act of a class alone on a program of type event, or one of its sessions.
     */
    public static function refusal(): Refusal
    {
        return new Refusal(RefusalCode::NotAClass, self::WORDS, 'The program is of type event, which has none of what a class alone has.');
    }

    /**
     * The refusal where a program is an event; null for a class.
     *
     * @param  Program  $program  The program.
     */
    public static function ofProgram(Program $program): ?Refusal
    {
        return $program->type === ProgramType::ClassProgram ? null : self::refusal();
    }

    /**
     * The refusal where a session's program is an event; null for a session of a class.
     *
     * @param  Session  $session  The session.
     */
    public static function ofSession(Session $session): ?Refusal
    {
        return Program::query()->whereKey($session->program_id)->value('type') === ProgramType::ClassProgram ? null : self::refusal();
    }
}
