<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Program;
use App\ApiClient\SessionNamed;
use App\Enums\CalendarSeats;

/**
 * One program's card on the member's page of classes (docs/design.md EVT-17, POR-8), from the program as
 * listPrograms answers it to the person: its first category as the mark, or "Class"; its name; who can come
 * ({@see SessionRequestWords::whoCanCome()}); one line with its dot; and what its one button says; with its
 * categories and whether a class of it is coming, by which the catalog groups and keeps it
 * ({@see ClassCatalog}). Every fact is the server's; this chooses only the words.
 *
 * - **The line:** green, "Next class" and its day, where the server names a class coming; else amber,
 *   "You're interested", where the person has an open request for it; else grey, "Nothing scheduled".
 * - **The button:** "Details" where a class is coming or the person has asked; "I'm interested!", as
 *   the main type of button, where the server's `yours` says they may ask now; "Details" otherwise.
 */
final readonly class ProgramCard
{
    /** The mark of a program with no category. */
    public const string CLASS_MARK = 'Class';

    /** What the button says where there is something to read. */
    public const string DETAILS = 'Details';

    /** What the button says where the person may ask for a class. */
    public const string ASK = 'I\'m interested!';

    /** How a day is written on the card. */
    public const string DAY = 'D j F';

    /**
     * @param  string  $href  The program's page.
     * @param  string  $mark  Its first category, or "Class".
     * @param  string  $name  Its name.
     * @param  list<string>  $who  Who can come, each as a small plain mark.
     * @param  string  $line  The one line beside the dot.
     * @param  CalendarSeats  $dot  The dot's colour: green for a class coming, amber for asked, grey for nothing.
     * @param  string  $action  What the one button says.
     * @param  bool  $actionLeads  Whether the button is the page's main type.
     * @param  list<array{id: string, name: string}>  $categories  Its categories, in the order the server gives them.
     * @param  bool  $scheduled  Whether the server names a class of it coming.
     */
    public function __construct(
        public string $href,
        public string $mark,
        public string $name,
        public array $who,
        public string $line,
        public CalendarSeats $dot,
        public string $action,
        public bool $actionLeads,
        public array $categories,
        public bool $scheduled,
    ) {}

    /**
     * The card for one program.
     *
     * @param  Program  $program  The program, as listPrograms answers it.
     * @param  string  $href  Its page.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the next class's day is read.
     */
    public static function of(Program $program, string $href, \DateTimeZone $zone): self
    {
        $next = $program->nextSession;
        $asked = $program->yours?->sessionRequest !== null;
        $mayAsk = $program->yours !== null && $program->yours->mayRequest;
        [$line, $dot] = match (true) {
            $next !== null => ['Next class '.$next->startsAt->setTimezone($zone)->format(self::DAY), CalendarSeats::Plenty],
            $asked => ['You\'re interested', CalendarSeats::Few],
            default => ['Nothing scheduled', CalendarSeats::NoSignUp],
        };
        $leads = $next === null && ! $asked && $mayAsk;

        return new self(
            $href,
            $program->categories[0]->name ?? self::CLASS_MARK,
            $program->name,
            SessionRequestWords::whoCanCome($program->whoCanCome),
            $line,
            $dot,
            $leads ? self::ASK : self::DETAILS,
            $leads,
            array_map(static fn (SessionNamed $category): array => ['id' => $category->id, 'name' => $category->name], $program->categories),
            $next !== null,
        );
    }
}
