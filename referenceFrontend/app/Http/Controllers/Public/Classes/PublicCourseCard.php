<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\CalendarNamed;
use App\ApiClient\Course;
use App\ApiClient\CoursePicture;
use App\ApiClient\EventAudience;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\Enums\CalendarSeats;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Support\Admin\MoneyAmount;
use App\Support\Calendar\CalendarEvent;
use App\Support\Portal\ClassRequestWords;

/**
 * One course's card on the visitor's Classes page (docs/design.md POR-8, EVT-2, EVT-5, EVT-6), from the
 * course as listCourses answers it to a visitor and, where it has a class coming, that class's line as the
 * calendar draws it ({@see CalendarEvent}). Every fact is the server's; this chooses only the words.
 *
 * The card is one link to the course's own page: its picture where it has one; who can come as small
 * marks, "Members" first for a course for members; its name; the first line of its description; when its
 * next class starts, with the seats as the calendar's dot and words where few are left or it is full, or
 * "No dates scheduled" with "Request one"; and the price a visitor pays, with the member's small under it,
 * or, for a course for members, the member's price with "For members" under it, since no visitor pays it.
 */
final readonly class PublicCourseCard
{
    /** The mark of a course for members. */
    public const string MEMBERS = 'Members';

    /** The line of a course with no class coming. */
    public const string NO_DATES = 'No dates scheduled';

    /** What a course with no class coming offers. */
    public const string ASK = 'Request one';

    /** The line under the member's price of a course for members. */
    public const string FOR_MEMBERS = 'For members';

    /**
     * @param  string  $id  The course's id.
     * @param  string  $name  Its name.
     * @param  string  $href  Where the card leads: the course's page.
     * @param  ?CoursePicture  $picture  Its picture, as the API gives it, which the tile draws at the address anyone may fetch; null for none.
     * @param  list<array{id: string, name: string}>  $categories  Its categories, in the order the server gives them.
     * @param  list<string>  $who  Who can come, each a small mark, "Members" first for a course for members.
     * @param  ?string  $line  The first line of its description that holds words; null for none.
     * @param  ?\DateTimeImmutable  $next  When its next class starts; null for none.
     * @param  ?string  $seatsWords  How that class's seats stand, where few are left or it is full; null otherwise.
     * @param  CalendarSeats  $seats  The dot beside those words.
     * @param  ?string  $price  The price a visitor pays, or a member's for a course for members; null where it states none.
     * @param  ?string  $otherPrice  The member's price, small under it, or "For members" for a course for members; null for none.
     * @param  bool  $needsInstructors  Whether it needs more instructors (EVT-41).
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $href,
        public ?CoursePicture $picture,
        public array $categories,
        public array $who,
        public ?string $line,
        public ?\DateTimeImmutable $next,
        public ?string $seatsWords,
        public CalendarSeats $seats,
        public ?string $price,
        public ?string $otherPrice,
        public bool $needsInstructors,
    ) {}

    /**
     * The card of a course.
     *
     * @param  Course  $course  The course, as listCourses answers it to a visitor.
     * @param  string  $href  Where the card leads.
     * @param  ?CalendarEvent  $nextLine  Its next class's line, as the calendar draws it; null where none is coming or the calendar does not list it.
     */
    public static function of(Course $course, string $href, ?CalendarEvent $nextLine): self
    {
        $who = ClassRequestWords::whoCanCome($course->whoCanCome);
        $members = $course->whoCanCome->audience === EventAudience::Members;
        if ($members) {
            $who = [self::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== ClassRequestWords::FOR_MEMBERS))];
        }
        $prices = $members ? self::membersPrices($course->pricingLevels) : self::prices($course->pricingLevels);
        $shownSeats = $nextLine !== null && in_array($nextLine->seats, [CalendarSeats::Few, CalendarSeats::Full], true);

        return new self(
            $course->id,
            $course->name,
            $href,
            $course->picture,
            array_map(static fn (CalendarNamed $category): array => ['id' => $category->id, 'name' => $category->name], $course->categories),
            $who,
            self::firstLine($course->descriptionText),
            $course->nextClass?->startsAt,
            $shownSeats ? $nextLine->seatsWords : null,
            $shownSeats ? $nextLine->seats : CalendarSeats::Plenty,
            $prices['price'],
            $prices['otherPrice'],
            $course->needsMoreInstructors,
        );
    }

    /**
     * The price a visitor pays and the member's under it, as a card and the course's page say them: one
     * level's amounts, or, where several are offered, the least visitor's price as "From" that amount and
     * no member's price.
     *
     * @param  list<PricingLevel>  $levels  The course's pricing levels, as the API answered them.
     * @return array{price: ?string, otherPrice: ?string}
     */
    public static function prices(array $levels): array
    {
        $offered = CourseWords::offered($levels);
        if (count($offered) > 1) {
            return ['price' => CourseWords::across($offered, 'nonmemberPrice'), 'otherPrice' => null];
        }

        return ['price' => self::amount($offered[0]->nonmemberPrice ?? null), 'otherPrice' => self::members($offered[0] ?? null)];
    }

    /**
     * The price of a course for members, as a card and the course's page say it: the member's price of its
     * one level, or the least of its levels' as "From" that amount, with "For members" under it; null where
     * no level states one.
     *
     * @param  list<PricingLevel>  $levels  The course's pricing levels, as the API answered them.
     * @return array{price: ?string, otherPrice: ?string}
     */
    public static function membersPrices(array $levels): array
    {
        $offered = CourseWords::offered($levels);
        $price = count($offered) > 1 ? CourseWords::across($offered, 'memberPrice') : self::amount($offered[0]->memberPrice ?? null);
        if ($price === CourseWords::NOT_SET) {
            $price = null;
        }

        return ['price' => $price, 'otherPrice' => $price === null ? null : self::FOR_MEMBERS];
    }

    /**
     * Whether it has a class coming.
     */
    public function scheduled(): bool
    {
        return $this->next !== null;
    }

    /**
     * The first line of a description that holds words; null for none.
     *
     * @param  string  $description  The description as plain text, the API's `descriptionText`.
     */
    private static function firstLine(string $description): ?string
    {
        foreach (preg_split('/\R/', $description) ?: [] as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        return null;
    }

    /**
     * An amount as the card says it: "Free" for zero; null for none stated.
     *
     * @param  ?Money  $money  The amount.
     */
    private static function amount(?Money $money): ?string
    {
        return match (true) {
            $money === null => null,
            $money->amount === 0 => 'Free',
            default => MoneyAmount::shown($money->amount, $money->currency),
        };
    }

    /**
     * The member's price under the visitor's: "Members $25", or "Members free"; null where the level states
     * no member's price, or where both are free.
     *
     * @param  ?PricingLevel  $level  The one level offered.
     */
    private static function members(?PricingLevel $level): ?string
    {
        $members = $level?->memberPrice;
        if ($members === null || ($members->amount === 0 && ($level->nonmemberPrice->amount ?? 0) === 0)) {
            return null;
        }

        return $members->amount === 0 ? 'Members free' : 'Members '.MoneyAmount::shown($members->amount, $members->currency);
    }
}
