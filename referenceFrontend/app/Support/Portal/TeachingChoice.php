<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Program;
use App\ApiClient\Session;
use App\ApiClient\TeachingOffer;

/**
 * One line of the dropdown of "Interested in teaching a program" (docs/design.md EVT-18, EVT-41, POR-12),
 * and what choosing it makes. The dropdown has two groups.
 *
 * - **Needs a teacher:** each program that needs more instructors (`needsMoreInstructors`, EVT-41's rule,
 *   the programs the card "Programs that need teachers" lists to everyone), by name, then each coming class
 *   with no instructor, by its start, named with its day. A program or class of a program the person is certified to teach, being on its
 *   list of instructors, makes an offer to teach ({@see self::OFFER_PROGRAM}, {@see self::OFFER_CLASS});
 *   any other makes an instructor application for its program ({@see self::APPLY}).
 * - **All programs:** every other program the person may be offered, by name: no program they are on the
 *   list of instructors of, and none whose application stands in the first group.
 *
 * A program applied for reads "(applied)" and one offered for "(offered)", and each is drawn disabled, as is
 * a program the server's `yours` says the person may not apply for now. A line's value names what it makes
 * and its record: `apply-{programId}`, with `-{sessionId}` for a class, `offerProgram-{programId}` or
 * `offerClass-{sessionId}`.
 */
final readonly class TeachingChoice
{
    /** The dropdown's first group. */
    public const string NEEDS_TEACHER = 'Needs a teacher';

    /** The dropdown's second group. */
    public const string ALL_PROGRAMS = 'All programs';

    /** What makes an instructor application for a program. */
    public const string APPLY = 'apply';

    /** What makes an offer to teach a program, with the dates the person can. */
    public const string OFFER_PROGRAM = 'offerProgram';

    /** What makes an offer to teach a class. */
    public const string OFFER_CLASS = 'offerClass';

    /** What follows the name of a program the person applied for. */
    public const string APPLIED = ' (applied)';

    /** What follows the name of a program or class the person offered to teach. */
    public const string OFFERED = ' (offered)';

    /** What the form says where nothing can be chosen. */
    public const string NONE = "You can't apply to teach any program now.";

    /**
     * @param  string  $value  What the dropdown sends.
     * @param  string  $label  What the dropdown shows.
     * @param  bool  $needsTeacher  Whether it stands in the first group.
     * @param  string  $makes  What choosing it makes: {@see self::APPLY}, {@see self::OFFER_PROGRAM} or {@see self::OFFER_CLASS}.
     * @param  string  $programId  Its program's id.
     * @param  bool  $disabled  Whether it cannot be chosen.
     */
    public function __construct(
        public string $value,
        public string $label,
        public bool $needsTeacher,
        public string $makes,
        public string $programId,
        public bool $disabled,
    ) {}

    /**
     * The lines to choose from, the first group first.
     *
     * @param  list<Program>  $programs  The programs, as listPrograms answers them to the person.
     * @param  list<Session>  $classes  The coming classes with no instructor, as listSessions answers them.
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a class's day is named.
     * @return list<self>
     */
    public static function choices(array $programs, array $classes, array $offers, \DateTimeZone $zone): array
    {
        $byId = [];
        foreach ($programs as $program) {
            $byId[$program->id] = $program;
        }
        $first = [];
        $named = $programs;
        usort($named, static fn (Program $one, Program $other): int => mb_strtolower($one->name) <=> mb_strtolower($other->name));
        foreach ($named as $program) {
            if ($program->needsMoreInstructors === true) {
                $first[] = self::instructorOf($program)
                    ? self::offer(self::OFFER_PROGRAM, $program->id, $program->id, $program->name, self::offered($offers, static fn (TeachingOffer $one): bool => $one->session === null && $one->program->id === $program->id))
                    : self::apply($program, $program->name, '', true);
            }
        }
        $coming = [];
        foreach ($classes as $class) {
            $program = $byId[$class->program->id] ?? null;
            if ($program !== null) {
                $coming[] = [$class->startsAt->getTimestamp(), $class, $program, $class->title.', '.$class->startsAt->setTimezone($zone)->format(ProgramCard::DAY)];
            }
        }
        usort($coming, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        foreach ($coming as [, $class, $program, $label]) {
            $first[] = self::instructorOf($program)
                ? self::offer(self::OFFER_CLASS, $class->id, $program->id, $label, self::offered($offers, static fn (TeachingOffer $one): bool => $one->session?->id === $class->id))
                : self::apply($program, $label, '-'.$class->id, true);
        }
        $applied = array_map(static fn (self $choice): string => $choice->programId, array_filter($first, static fn (self $choice): bool => $choice->makes === self::APPLY));
        $rest = [];
        foreach ($named as $program) {
            if (! self::instructorOf($program) && ! in_array($program->id, $applied, true)) {
                $rest[] = self::apply($program, $program->name, '', false);
            }
        }

        return [...$first, ...$rest];
    }

    /**
     * What a value sent names: what it makes and the id of its program or class; null for a value no line
     * sends.
     *
     * @param  string  $value  The value sent.
     * @return ?array{makes: string, id: string}
     */
    public static function read(string $value): ?array
    {
        if (preg_match('/^('.self::APPLY.'|'.self::OFFER_PROGRAM.'|'.self::OFFER_CLASS.')-([A-Za-z0-9]{22})(?:-[A-Za-z0-9]{22})?$/', $value, $found) !== 1) {
            return null;
        }
        if ($found[1] !== self::APPLY && strlen($value) !== strlen($found[1]) + 23) {
            return null;
        }

        return ['makes' => $found[1], 'id' => $found[2]];
    }

    /**
     * Whether the person is on the program's list of instructors, so certified to teach it (CERT-11).
     *
     * @param  Program  $program  The program.
     */
    private static function instructorOf(Program $program): bool
    {
        return $program->yours?->instructor !== null;
    }

    /**
     * A line that makes an instructor application for a program.
     *
     * @param  Program  $program  The program.
     * @param  string  $label  The program's name, or the class's title with its day.
     * @param  string  $class  `-{sessionId}` for a class; empty for the program.
     * @param  bool  $needsTeacher  Whether it stands in the first group.
     */
    private static function apply(Program $program, string $label, string $class, bool $needsTeacher): self
    {
        $applied = $program->yours?->instructorApplication !== null;

        return new self(self::APPLY.'-'.$program->id.$class, $label.($applied ? self::APPLIED : ''), $needsTeacher, self::APPLY, $program->id, $applied || ! ($program->yours->mayApply ?? false));
    }

    /**
     * A line that makes an offer to teach.
     *
     * @param  string  $makes  {@see self::OFFER_PROGRAM} or {@see self::OFFER_CLASS}.
     * @param  string  $id  The program's or the class's id.
     * @param  string  $programId  Its program's id.
     * @param  string  $label  The program's name, or the class's title with its day.
     * @param  bool  $offered  Whether the person's offer for it is open.
     */
    private static function offer(string $makes, string $id, string $programId, string $label, bool $offered): self
    {
        return new self($makes.'-'.$id, $label.($offered ? self::OFFERED : ''), true, $makes, $programId, $offered);
    }

    /**
     * Whether one of the person's open offers is for a line.
     *
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @param  \Closure(TeachingOffer): bool  $isFor  Whether an offer is for the line.
     */
    private static function offered(array $offers, \Closure $isFor): bool
    {
        foreach ($offers as $offer) {
            if ($isFor($offer)) {
                return true;
            }
        }

        return false;
    }
}
