<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\Program;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramPicture;
use App\ApiClient\SessionNamed;
use App\Enums\CalendarSeats;
use App\Http\Controllers\Admin\Programs\ProgramWords;
use App\Support\Admin\MoneyAmount;
use App\Support\Calendar\CalendarSession;
use App\Support\Portal\SessionRequestWords;

/**
 * One program's card on the visitor's Classes page (docs/design.md POR-8, EVT-2, EVT-5, EVT-6), from the
 * program as listPrograms answers it to a visitor and, where it has a class coming, that class's line as the
 * calendar draws it ({@see CalendarSession}). Every fact is the server's; this chooses only the words.
 *
 * The card is one link to the program's own page: its picture where it has one; who can come as small
 * marks, "Members" first for a program for members; its name; the first line of its description; when its
 * next class starts, with the seats as the calendar's dot and words where few are left or it is full, or
 * "No dates scheduled" with "Request one"; and the price a visitor pays, with the member's small under it,
 * or, for a program for members, the member's price with "For members" under it, since no visitor pays it.
 */
final readonly class PublicProgramCard
{
    /** The mark of a program for members. */
    public const string MEMBERS = 'Members';

    /** The line of a program with no class coming. */
    public const string NO_DATES = 'No dates scheduled';

    /** What a program with no class coming offers. */
    public const string ASK = 'Request one';

    /** The line under the member's price of a program for members. */
    public const string FOR_MEMBERS = 'For members';

    /**
     * @param  string  $id  The program's id.
     * @param  string  $name  Its name.
     * @param  string  $href  Where the card leads: the program's page.
     * @param  ?ProgramPicture  $picture  Its picture, as the API gives it, which the tile draws at the address anyone may fetch; null for none.
     * @param  list<array{id: string, name: string}>  $categories  Its categories, in the order the server gives them.
     * @param  list<string>  $who  Who can come, each a small mark, "Members" first for a program for members.
     * @param  ?string  $line  The first line of its description that holds words; null for none.
     * @param  ?\DateTimeImmutable  $next  When its next class starts; null for none.
     * @param  ?string  $seatsWords  How that class's seats stand, where few are left or it is full; null otherwise.
     * @param  CalendarSeats  $seats  The dot beside those words.
     * @param  ?string  $price  The price a visitor pays, or a member's for a program for members; null where it states none.
     * @param  ?string  $otherPrice  The member's price, small under it, or "For members" for a program for members; null for none.
     * @param  bool  $needsInstructors  Whether it needs more instructors (EVT-41).
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $href,
        public ?ProgramPicture $picture,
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
     * The card of a program.
     *
     * @param  Program  $program  The program, as listPrograms answers it to a visitor.
     * @param  string  $href  Where the card leads.
     * @param  ?CalendarSession  $nextLine  Its next class's line, as the calendar draws it; null where none is coming or the calendar does not list it.
     */
    public static function of(Program $program, string $href, ?CalendarSession $nextLine): self
    {
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);
        $members = $program->whoCanCome->audience === ProgramAudience::Members;
        if ($members) {
            $who = [self::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== SessionRequestWords::FOR_MEMBERS))];
        }
        $prices = $members ? self::membersPrices($program->pricingLevels) : self::prices($program->pricingLevels);
        $shownSeats = $nextLine !== null && in_array($nextLine->seats, [CalendarSeats::Few, CalendarSeats::Full], true);

        return new self(
            $program->id,
            $program->name,
            $href,
            $program->picture,
            array_map(static fn (SessionNamed $category): array => ['id' => $category->id, 'name' => $category->name], $program->categories),
            $who,
            self::firstLine($program->descriptionText),
            $program->nextSession?->startsAt,
            $shownSeats ? $nextLine->seatsWords : null,
            $shownSeats ? $nextLine->seats : CalendarSeats::Plenty,
            $prices['price'],
            $prices['otherPrice'],
            $program->needsMoreInstructors === true,
        );
    }

    /**
     * The price a visitor pays and the member's under it, as a card and the program's page say them: one
     * level's amounts, or, where several are offered, the least visitor's price as "From" that amount and
     * no member's price.
     *
     * @param  list<PricingLevel>  $levels  The program's pricing levels, as the API answered them.
     * @return array{price: ?string, otherPrice: ?string}
     */
    public static function prices(array $levels): array
    {
        $offered = ProgramWords::offered($levels);
        if (count($offered) > 1) {
            return ['price' => ProgramWords::across($offered, 'nonmemberPrice'), 'otherPrice' => null];
        }

        return ['price' => self::amount($offered[0]->nonmemberPrice ?? null), 'otherPrice' => self::members($offered[0] ?? null)];
    }

    /**
     * The price of a program for members, as a card and the program's page say it: the member's price of its
     * one level, or the least of its levels' as "From" that amount, with "For members" under it; null where
     * no level states one.
     *
     * @param  list<PricingLevel>  $levels  The program's pricing levels, as the API answered them.
     * @return array{price: ?string, otherPrice: ?string}
     */
    public static function membersPrices(array $levels): array
    {
        $offered = ProgramWords::offered($levels);
        $price = count($offered) > 1 ? ProgramWords::across($offered, 'memberPrice') : self::amount($offered[0]->memberPrice ?? null);
        if ($price === ProgramWords::NOT_SET) {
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
