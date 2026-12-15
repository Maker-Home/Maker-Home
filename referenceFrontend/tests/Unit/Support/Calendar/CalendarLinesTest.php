<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\ApiClient\Session as Answer;
use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarMark;
use App\Support\Calendar\CalendarSession;
use PHPUnit\Framework\TestCase;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * Each moment is counted from the clock. Every fact of a line is the server's; these hold the words a
 * line puts on them, and that nothing is worked out.
 */
final class CalendarLinesTest extends TestCase
{
    /** The organization's time zone in these tests, whose clocks change. */
    private const string ZONE = 'America/New_York';

    /**
     * Today, in the organization's time zone.
     */
    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::ZONE));
    }

    /**
     * A moment some days on, at an hour where the organization is.
     *
     * @param  int  $days  How many days after today.
     * @param  int  $hour  The hour.
     */
    private static function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return self::today()->modify('+'.$days.' days')->setTime($hour, 30);
    }

    /**
     * The line for an answer.
     *
     * @param  array<string, mixed>  $answer  The session as listSessions answers it.
     */
    private static function line(array $answer): CalendarSession
    {
        return CalendarLines::line(Answer::fromArray($answer), '/sessions/'.$answer['id'], new \DateTimeZone(self::ZONE));
    }

    /**
     * The words of a line's marks after the first.
     *
     * @param  CalendarSession  $line  The line.
     * @return list<string>
     */
    private static function marks(CalendarSession $line): array
    {
        return array_map(static fn (CalendarMark $mark): string => $mark->words, $line->marks);
    }

    public function test_a_visitor_reads_a_class_by_its_category_at_the_nonmembers_price_with_the_members_small_under_it(): void
    {
        $line = self::line(C::session('priced', 'A priced class', self::at(1)));

        $this->assertSame('Sample category', $line->type);
        $this->assertSame(CalendarTone::Teaching, $line->typeTone);
        $this->assertSame('A priced class', $line->title);
        $this->assertSame('6:30 pm to 8:30 pm · Area one', $line->whenAndWhere());
        $this->assertSame('$35.00', $line->price);
        $this->assertSame('members $20.00', $line->otherPrice);
        $this->assertSame('8 seats left', $line->seatsWords);
        $this->assertSame(CalendarSeats::Plenty, $line->seats);
        $this->assertSame('Details', $line->action);
        $this->assertFalse($line->actionLeads);
        $this->assertSame('/sessions/'.C::session('priced', '', self::at(1))['id'], $line->href);
        $this->assertSame(self::at(1)->format('Y-m-d'), $line->day());
        $this->assertSame(['Registration required'], self::marks($line));
    }

    public function test_an_event_for_members_answered_short_reads_its_title_and_time_under_for_members_with_no_place_seats_price_or_register(): void
    {
        $whole = C::session('members', 'Members night', self::at(2), zone: self::ZONE);
        $short = ['id' => $whole['id'], 'etag' => '"r66d6341541996b16fb0a8076309f0619"', 'title' => $whole['title'], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'startsAt' => $whole['startsAt'], 'endsAt' => $whole['endsAt'], 'startsOn' => $whole['startsOn'], 'whole' => false, 'type' => $whole['type'], 'program' => $whole['program']];

        $line = self::line($short);

        $this->assertSame([CalendarLines::FOR_MEMBERS, CalendarTone::Plain, 'Members night'], [$line->type, $line->typeTone, $line->title]);
        $this->assertSame('6:30 pm to 8:30 pm', $line->whenAndWhere(), 'No place.');
        $this->assertSame([null, null, null, CalendarSeats::NoSignUp], [$line->price, $line->otherPrice, $line->seatsWords, $line->seats]);
        $this->assertSame([CalendarLines::ACTION, false, false], [$line->action, $line->actionLeads, $line->mine]);
        $this->assertSame([[], [], []], [$line->asks, $line->lacks, $line->marks]);
        $this->assertSame(self::at(2)->format('Y-m-d'), $line->day());
    }

    public function test_an_event_for_members_answered_short_and_canceled_is_marked_canceled(): void
    {
        $whole = C::session('members', 'Members night', self::at(2), zone: self::ZONE);
        $short = ['id' => $whole['id'], 'etag' => '"r66d6341541996b16fb0a8076309f0619"', 'title' => $whole['title'], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'startsAt' => $whole['startsAt'], 'endsAt' => $whole['endsAt'], 'startsOn' => $whole['startsOn'], 'whole' => false, 'type' => $whole['type'], 'program' => $whole['program'],
            'cancellation' => ['canceledAt' => self::at(-1)->setTimezone(new \DateTimeZone('UTC'))->format(C::MOMENT), 'reason' => 'The room is flooded.']];

        $this->assertSame(['Canceled'], self::marks(self::line($short)));
    }

    public function test_a_member_reads_the_members_price_as_the_price_because_the_server_says_so(): void
    {
        $line = self::line(C::session('member', 'A class', self::at(1), ['priceFor' => 'member']));

        $this->assertSame('$20.00', $line->price);
        $this->assertSame('member price', $line->otherPrice);
    }

    public function test_a_member_who_pays_nothing_reads_free_alone_with_no_label_under_it(): void
    {
        $line = self::line(C::session('memberFree', 'A class', self::at(1), ['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(4000), null)]));

        $this->assertSame('Free', $line->price);
        $this->assertNull($line->otherPrice, 'The price a member pays is labelled once, and "Free" says all there is.');
    }

    public function test_a_free_members_price_reads_members_free_and_both_free_read_free_alone(): void
    {
        $membersFree = self::line(C::session('membersFree', 'A class', self::at(1), ['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(4000), null)]));
        $bothFree = self::line(C::session('bothFree', 'A class', self::at(1), ['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]));

        $this->assertSame('$40.00', $membersFree->price);
        $this->assertSame('members free', $membersFree->otherPrice);
        $this->assertSame('Free', $bothFree->price);
        $this->assertNull($bothFree->otherPrice);
    }

    public function test_an_event_with_several_pricing_levels_reads_from_its_lowest_price_with_nothing_under_it(): void
    {
        $levels = [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', C::money(2000), C::money(3500)),
            PricingLevelAnswers::level('LevelLevelLevelLevel02', 'VIP', C::money(6000), C::money(8000)),
        ];
        $line = self::line(C::session('levels', 'A class', self::at(1), ['pricingLevels' => $levels, 'severalPricingLevels' => true, 'lowestPrice' => C::money(3500)]));

        $this->assertSame('From $35.00', $line->price);
        $this->assertNull($line->otherPrice);
    }

    public function test_an_event_nobody_registers_for_reads_as_a_drop_in_that_is_free_and_needs_no_sign_up(): void
    {
        $line = self::line(C::dropIn('open', 'Open night', self::at(2)));

        $this->assertSame('Drop-in', $line->type);
        $this->assertSame(CalendarTone::Open, $line->typeTone);
        $this->assertSame('Free', $line->price);
        $this->assertNull($line->otherPrice);
        $this->assertSame('No sign-up needed', $line->seatsWords);
        $this->assertSame(CalendarSeats::NoSignUp, $line->seats);
        $this->assertSame(['Sample category'], self::marks($line), 'Its category follows as a plain mark.');
    }

    public function test_an_event_at_a_place_elsewhere_that_nobody_registers_for_needs_no_sign_up_and_its_place_is_its_words(): void
    {
        $line = self::line(C::dropIn('fair', 'A fair', self::at(3), [
            'place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'At a hall across town'],
        ]));

        $this->assertSame('No sign-up needed', $line->seatsWords);
        $this->assertSame(CalendarSeats::NoSignUp, $line->seats);
        $this->assertSame('At a hall across town', $line->place);
    }

    public function test_an_online_event_is_online_and_one_with_no_place_says_when_alone(): void
    {
        $online = self::line(C::session('online', 'Online class', self::at(1), ['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]]));
        $nowhere = self::line(C::session('nowhere', 'A class', self::at(1), ['place' => null]));

        $this->assertSame('Online', $online->place);
        $this->assertSame('6:30 pm to 8:30 pm', $nowhere->whenAndWhere());
    }

    public function test_the_server_standing_chooses_the_dot_and_the_words_and_the_number_left_is_the_servers(): void
    {
        $few = self::line(C::session('few', 'A class', self::at(1), ['seats' => ['limit' => 8, 'left' => 3, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]));
        $one = self::line(C::session('one', 'A class', self::at(1), ['seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]));
        $full = self::line(C::session('full', 'A class', self::at(1), ['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]));
        $noLimit = self::line(C::session('noLimit', 'A class', self::at(1), ['seats' => ['limit' => null, 'left' => null, 'status' => 'noLimit', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]));

        $this->assertSame(['3 seats left', CalendarSeats::Few], [$few->seatsWords, $few->seats]);
        $this->assertSame('1 seat left', $one->seatsWords);
        $this->assertSame(['Full', CalendarSeats::Full], [$full->seatsWords, $full->seats]);
        $this->assertNull($noLimit->seatsWords, 'No words where there is no limit.');
    }

    public function test_two_more_categories_at_most_follow_the_first_then_a_move_and_a_canceling(): void
    {
        $categories = [C::category('one', 'First'), C::category('two', 'Second'), C::category('three', 'Third'), C::category('four', 'Fourth')];
        $line = self::line(C::session('marked', 'A class', self::at(1), [
            'categories' => $categories,
            'move' => ['movedAt' => self::at(-1)->setTimezone(new \DateTimeZone('UTC'))->format(C::MOMENT), 'reason' => 'A sample reason.'],
            'cancellation' => ['canceledAt' => self::at(-1)->setTimezone(new \DateTimeZone('UTC'))->format(C::MOMENT), 'reason' => 'A sample reason.'],
        ]));

        $this->assertSame('First', $line->type);
        $this->assertSame(['Second', 'Third', 'Registration required', 'Moved', 'Canceled'], self::marks($line));
        $this->assertSame(CalendarTone::Lacking, $line->marks[3]->tone);
        $this->assertSame(CalendarTone::Stopped, $line->marks[4]->tone);
        $this->assertNull($line->seatsWords, 'A canceled session says nothing of its seats.');
    }

    public function test_a_line_carries_the_age_marks_alone_in_the_servers_words(): void
    {
        $line = self::line(C::session('asks', 'A class', self::at(1), ['asks' => [['type' => 'membersOnly', 'words' => 'For members.'], ['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'agreements', 'words' => 'Another sample sentence.'], ['type' => 'age', 'words' => 'Ages 16 and 17 come with a guardian']]]));

        $this->assertSame(['Ages 16 and up', 'Ages 16 and 17 come with a guardian'], $line->asks, 'The agreement and being for members are said on the session\'s page.');
    }
}
