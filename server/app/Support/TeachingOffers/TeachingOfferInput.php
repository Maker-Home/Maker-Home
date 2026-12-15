<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\Api\InputRecords;

/**
 * What an instructor offers to teach (docs/design.md EVT-18): a program with the starts they can teach, or a
 * class, with a note. The program or the class is the record itself, as the step that resolves a call's ids
 * found it ({@see InputRecords}), so it is not looked up again and is never given by an id alone.
 */
final readonly class TeachingOfferInput
{
    /**
     * @param  bool  $forSession  Whether it is an offer for a class, not a program.
     * @param  ?Program  $program  The program offered, in use; null for an offer for a class, and where the id sent names no program in use.
     * @param  ?Session  $session  The class offered; null for an offer for a program, and where the id sent names no event.
     * @param  list<\DateTimeImmutable>  $starts  The starts offered, for a program; empty for a class.
     * @param  ?string  $note  The note; null for none.
     */
    private function __construct(
        public bool $forSession,
        public ?Program $program,
        public ?Session $session,
        public array $starts,
        public ?string $note,
    ) {}

    /**
     * An offer for a program.
     *
     * @param  ?Program  $program  The program, in use; null where the id sent names no program in use.
     * @param  list<\DateTimeImmutable>  $starts  The starts offered.
     * @param  ?string  $note  The note; null for none.
     */
    public static function forProgram(?Program $program, array $starts, ?string $note): self
    {
        return new self(false, $program, null, $starts, $note);
    }

    /**
     * An offer for a class.
     *
     * @param  ?Session  $session  The class; null where the id sent names no event.
     * @param  ?string  $note  The note; null for none.
     */
    public static function forClass(?Session $session, ?string $note): self
    {
        return new self(true, null, $session, [], $note);
    }
}
