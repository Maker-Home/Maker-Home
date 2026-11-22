<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\CalendarEvent as Answer;
use App\Enums\CalendarSeats;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Portal\CourseCard;

/**
 * One course's card on the visitor's Classes page (docs/design.md POR-8, EVT-2), from its coming classes
 * as listEvents answers them to a visitor. Every word is the calendar's line for the soonest class
 * ({@see CalendarLines}): who can come as its age marks, the price the visitor pays
 * and the member's small under it, and each class's seats as its line says them. Its mark is the first
 * category of the soonest class, or "Class". Each class is its day, written as the member's Classes page
 * writes a day ({@see CourseCard::DAY}), and the link to its own page. Nothing is worked out here.
 */
final class PublicCourseCard
{
    /** @var list<array{href: string, day: string, seatsWords: ?string, seats: CalendarSeats}> Each coming class, the soonest first. */
    public array $classes = [];

    /**
     * @param  string  $mark  The first category of the soonest class, or "Class".
     * @param  string  $name  The course's name.
     * @param  list<string>  $asks  Who can come: the age marks of the soonest class, in the server's words.
     * @param  ?string  $price  The price a visitor pays; null where none is stated.
     * @param  ?string  $otherPrice  The member's price, small under it; null for none.
     */
    private function __construct(
        public readonly string $mark,
        public readonly string $name,
        public readonly array $asks,
        public readonly ?string $price,
        public readonly ?string $otherPrice,
    ) {}

    /**
     * The card of a course, from its soonest class.
     *
     * @param  Answer  $event  The soonest class, as listEvents answers it.
     * @param  CalendarEvent  $line  Its line, as the calendar draws it.
     */
    public static function of(Answer $event, CalendarEvent $line): self
    {
        return new self(
            $event->categories[0]->name ?? CourseCard::CLASS_MARK,
            $event->course === null ? $event->title : $event->course->name,
            $line->asks,
            $line->price,
            $line->otherPrice,
        );
    }

    /**
     * Add one coming class of the course.
     *
     * @param  CalendarEvent  $line  Its line, as the calendar draws it.
     * @param  \DateTimeImmutable  $today  Today, in the organization's time zone, from which its next day is told.
     */
    public function add(CalendarEvent $line, \DateTimeImmutable $today): void
    {
        $days = $line->days;
        sort($days);
        $from = $today->format('Y-m-d');
        $next = $days[0];
        foreach ($days as $day) {
            if ($day >= $from) {
                $next = $day;
                break;
            }
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $next, $today->getTimezone());
        $this->classes[] = [
            'href' => $line->href,
            'day' => $date === false ? $next : $date->format(CourseCard::DAY),
            'seatsWords' => $line->seatsWords,
            'seats' => $line->seats,
        ];
    }
}
