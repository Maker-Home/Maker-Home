<?php

declare(strict_types=1);

namespace Tests\Unit\PublicEvents;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Money;
use App\Enums\CalendarTone;
use App\Http\Controllers\Public\Events\EventPanel;
use PHPUnit\Framework\TestCase;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The words of an event's page, from readEvent's answer (App\Http\Controllers\Public\Events\EventPanel):
 * the first mark and the categories after it, the facts, the line of a series' days, what it asks, a
 * move, a canceling and the end, which of the sides or the one line is drawn, and each price in words,
 * the one the caller pays being the one the server names.
 */
final class EventPanelTest extends TestCase
{
    public function test_a_price_is_free_for_nothing_an_amount_with_its_currency_and_none_where_none_is_stated(): void
    {
        $this->assertSame('Free', EventPanel::price(new Money(0, 'USD')));
        $this->assertSame('$35.00', EventPanel::price(new Money(3500, 'USD')));
        $this->assertSame('3,500 JPY', EventPanel::price(new Money(3500, 'JPY')));
        $this->assertNull(EventPanel::price(null));
    }

    public function test_a_class_of_one_meeting_is_marked_by_its_first_category_and_the_next_two_follow_plain(): void
    {
        $panel = self::panel(['categories' => self::categories('One', 'Two', 'Three', 'Four')]);

        $this->assertSame(['One', CalendarTone::Teaching, ['Two', 'Three']], [$panel->mark, $panel->tone, $panel->marks]);
    }

    public function test_an_event_with_no_category_is_marked_by_its_type(): void
    {
        $this->assertSame(['Class', CalendarTone::Teaching], [self::panel(['categories' => []])->mark, self::panel(['categories' => []])->tone]);
        $general = self::panel(['type' => 'generalEvent', 'categories' => []]);
        $this->assertSame(['Event', CalendarTone::Plain, []], [$general->mark, $general->tone, $general->marks]);
    }

    public function test_an_event_nobody_registers_for_is_a_drop_in_says_no_sign_up_and_just_come(): void
    {
        $panel = self::panel(['registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], 'categories' => self::categories('One', 'Two', 'Three')]);

        $this->assertSame(['Drop-in', CalendarTone::Open, ['One', 'Two']], [$panel->mark, $panel->tone, $panel->marks]);
        $this->assertSame(['label' => 'Seats', 'value' => 'No sign-up needed', 'attention' => false], self::getDetail($panel, 'Seats'));
        $this->assertNotContains('Price', array_column($panel->details, 'label'), 'An event nobody registers for has no price to pay.');
        $this->assertFalse($panel->sides);
        $this->assertSame(EventPanel::JUST_COME, $panel->line);
    }

    public function test_a_series_on_one_weekday_counts_that_weekday_and_on_several_counts_its_meetings(): void
    {
        $weekly = self::panel(['meetings' => [self::meeting('2030-01-02T18:00:00Z'), self::meeting('2030-01-09T18:00:00Z'), self::meeting('2030-01-16T18:00:00Z')]]);
        $this->assertSame('Class · 3 Wednesdays', $weekly->mark);
        $this->assertSame(['One'], $weekly->marks);
        $this->assertSame(['From Wed 2 January', '6:00 pm to 9:00 pm'], $weekly->details[0]['value']);
        $this->assertSame('Meets on Wed 2 January, Wed 9 January and Wed 16 January.', $weekly->meetingDays);

        $mixed = self::panel(['type' => 'generalEvent', 'meetings' => [self::meeting('2030-01-02T18:00:00Z'), self::meeting('2030-01-03T18:00:00Z')]]);
        $this->assertSame(['Event · 2 meetings', CalendarTone::Plain], [$mixed->mark, $mixed->tone]);
        $this->assertSame('Meets on Wed 2 January and Thu 3 January.', $mixed->meetingDays);
    }

    public function test_times_are_shown_in_the_organizations_zone(): void
    {
        $panel = EventPanel::of(self::event(['meetings' => [self::meeting('2030-01-03T02:30:00Z')]]), new \DateTimeZone('America/New_York'));

        $this->assertSame(['Wed 2 January', '9:30 pm to 12:30 am'], $panel->details[0]['value']);
        $this->assertNull($panel->meetingDays);
    }

    public function test_seats_are_the_servers_left_and_limit_amber_when_few_full_when_full_and_absent_with_no_limit(): void
    {
        $this->assertSame(['label' => 'Seats', 'value' => '8 of 8 left', 'attention' => false], self::getDetail(self::panel(), 'Seats'));
        $this->assertSame(['label' => 'Seats', 'value' => '2 of 8 left', 'attention' => true], self::getDetail(self::panel(['seats' => ['limit' => 8, 'left' => 2, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]), 'Seats'));
        $this->assertSame(['label' => 'Seats', 'value' => 'Full', 'attention' => true], self::getDetail(self::panel(['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]), 'Seats'));
        $this->assertNotContains('Seats', array_column(self::panel(['seats' => ['limit' => null, 'left' => null, 'status' => 'noLimit', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]])->details, 'label'));
    }

    public function test_the_facts_say_when_where_how_long_both_prices_and_who_can_come_in_that_order(): void
    {
        $panel = self::panel(['pricingLevels' => self::prices(2000, 3500, 0)]);

        $this->assertSame(['When', 'Location', 'Length', 'Price', 'Member price', 'Seats'], array_column($panel->details, 'label'));
        $this->assertSame('3 hours', self::getDetail($panel, 'Length')['value']);
        $this->assertSame(['$35.00', '$20.00'], [self::getDetail($panel, 'Price')['value'], self::getDetail($panel, 'Member price')['value']]);
        $series = self::panel(['meetings' => [self::meeting('2030-01-02T18:00:00Z'), self::meeting('2030-01-09T18:00:00Z')]]);
        $this->assertSame('3 hours each', self::getDetail($series, 'Length')['value']);
    }

    public function test_a_materials_fee_is_a_fact_only_where_one_is_stated_and_is_not_nothing(): void
    {
        $this->assertSame(['label' => 'Materials', 'value' => '$15.00', 'attention' => false], self::getDetail(self::panel(['pricingLevels' => self::prices(0, 4000, 1500)]), 'Materials'));
        $this->assertNotContains('Materials', array_column(self::panel(['pricingLevels' => self::prices(0, 4000, 0)])->details, 'label'));
        $this->assertNotContains('Materials', array_column(self::panel()->details, 'label'));
    }

    public function test_where_names_the_area_with_its_address_or_online_and_no_place_is_no_fact(): void
    {
        $this->assertSame('Area one', self::panel()->details[1]['value']);
        $address = ['lines' => ['1 Sample Street', 'Unit 2'], 'city' => 'Sample City', 'region' => 'FL', 'postalCode' => '33600', 'country' => 'US'];
        $this->assertSame(['Area one', '1 Sample Street, Unit 2, Sample City, FL 33600, US'], self::panel(['place' => ['type' => 'area', 'area' => ['id' => str_repeat('r', 22), 'etag' => '"rb12b7158cfbad877174a04d8969cacda"', 'name' => 'Area one'], 'address' => $address, 'words' => null]])->details[1]['value']);
        $this->assertSame('Online', self::panel(['place' => ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]])->details[1]['value']);
        $this->assertNotContains('Where', array_column(self::panel(['place' => null])->details, 'label'));
    }

    public function test_what_it_asks_is_the_servers_words_in_one_line(): void
    {
        $panel = self::panel(['asks' => [['type' => 'membersOnly', 'words' => 'It is for members only.'], ['type' => 'age', 'words' => 'Ages 16 and up'], ['type' => 'agreements', 'words' => 'You sign the liability waiver first.']]]);

        $this->assertSame('It is for members only. Ages 16 and up. You sign the liability waiver first.', $panel->asks, 'A mark is made a sentence; a sentence is kept as it is.');
        $this->assertNull(self::panel()->asks);
    }

    public function test_a_move_keeps_the_sides_and_a_canceling_or_the_end_draws_neither_sides_nor_line(): void
    {
        $moved = self::panel(['move' => ['movedAt' => '2030-01-01T00:00:00Z', 'reason' => 'Painting.']]);
        $this->assertSame(['Moved: Painting.', true], [$moved->notice, $moved->sides]);
        $this->assertSame('This event has moved.', self::panel(['move' => ['movedAt' => '2030-01-01T00:00:00Z', 'reason' => null]])->notice, 'The short answer gives no reason.');

        $canceled = self::panel(['registration' => 'none', 'move' => ['movedAt' => '2030-01-01T00:00:00Z', 'reason' => 'Painting.'], 'cancellation' => ['canceledAt' => '2030-01-01T00:00:00Z', 'reason' => 'Snow.']]);
        $this->assertSame(['Canceled: Snow.', false, null], [$canceled->notice, $canceled->sides, $canceled->line]);

        $over = self::panel(['over' => true]);
        $this->assertSame(['This event is over.', false, null], [$over->notice, $over->sides, $over->line]);
    }

    public function test_each_side_has_its_price_and_the_caller_pays_the_one_the_server_names(): void
    {
        $visitor = self::panel(['pricingLevels' => self::prices(0, 4000, null)]);
        $this->assertSame(['$40.00', 'Free', true, '$40.00', false, false], [$visitor->nonmemberPrice, $visitor->memberPrice, $visitor->memberFree, $visitor->yourPrice, $visitor->yourPriceIsMembers, $visitor->yourFree]);

        $member = self::panel(['priceFor' => 'member', 'pricingLevels' => self::prices(16000, 22000, null)]);
        $this->assertSame(['$160.00', false, '$160.00', true, false], [$member->memberPrice, $member->memberFree, $member->yourPrice, $member->yourPriceIsMembers, $member->yourFree]);

        $freeForMember = self::panel(['priceFor' => 'member']);
        $this->assertSame(['Free', true, true], [$freeForMember->yourPrice, $freeForMember->yourPriceIsMembers, $freeForMember->yourFree]);

        $forMembersOnly = self::panel(['pricingLevels' => self::prices(1000, null, null)]);
        $this->assertNull($forMembersOnly->nonmemberPrice);
    }

    public function test_the_description_is_read_as_markdown_and_an_empty_one_is_nothing(): void
    {
        $this->assertCount(2, self::panel(['description' => "First line.\r\n\n  Second line.  \n"])->text->nodes ?? [], 'Two paragraphs.');
        $this->assertTrue(self::panel(['description' => ''])->text->isEmpty());
    }

    /**
     * The panel of an event, in UTC.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private static function panel(array $fields = []): EventPanel
    {
        return EventPanel::of(self::event($fields), new \DateTimeZone('UTC'));
    }

    public function test_a_person_waiting_reads_how_a_seat_that_opens_is_given_out_and_anyone_else_until_when_it_is_for_the_waiting_list(): void
    {
        $zone = new \DateTimeZone('UTC');
        $entry = ['id' => str_repeat('w', 22), 'etag' => '"r87335453b9a18cabcc50bc2a621aba2c"', 'event' => ['id' => str_repeat('e', 22), 'etag' => '"r243e39a8d8890283701ffc07c2711880"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting',
            'person' => null, 'position' => 1, 'offerExpiresAt' => null, 'offerShared' => null, 'createdAt' => null, 'endedAt' => null];
        $yours = ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => $entry, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $until = (new \DateTimeImmutable('now', $zone))->setTime(23, 59);

        $everyone = EventPanel::of(self::event(['yours' => $yours, 'waitlistMode' => 'everyone']), $zone);
        $inTurn = EventPanel::of(self::event(['yours' => $yours, 'waitlistMode' => 'inTurn']), $zone);
        $reserved = EventPanel::of(self::event(['seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => $until->format('Y-m-d\TH:i:s\Z')]]), $zone);

        $this->assertSame('When a seat opens, everyone waiting is told and the first to sign up has it.', $everyone->waitlist);
        $this->assertSame('When a seat opens, it is offered to the next in line.', $inTurn->waitlist);
        $this->assertSame('A seat is open for the waiting list until 11:59 pm.', $reserved->waitlist);
        $this->assertNull(EventPanel::of(self::event(), $zone)->waitlist);
    }

    /**
     * readEvent's answer: a class of one meeting in an area, for everyone, that people register for here.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private static function event(array $fields = []): CalendarEvent
    {
        return CalendarEvent::fromArray(C::given([
            'id' => str_repeat('e', 22),
            'etag' => '"r243e39a8d8890283701ffc07c2711880"', 'title' => 'Sample class', 'description' => 'A sample class.', 'type' => 'class',
            'course' => null, 'categories' => self::categories('One'), 'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => str_repeat('r', 22), 'etag' => '"rb12b7158cfbad877174a04d8969cacda"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            'meetings' => [self::meeting('2030-01-02T18:00:00Z')],
            'registration' => 'here', 'seats' => ['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => self::prices(0, 4000, null), 'priceFor' => 'nonmember', 'asks' => [], 'ageLines' => [],
            'whole' => true, 'agreementsAsked' => false, 'over' => false, 'move' => null, 'cancellation' => null,
            'terms' => ['cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'fullRefundUntil' => null, 'registrationClosesAt' => null, 'registrationClosesHoursBefore' => 0], 'yours' => null,
            ...$fields,
        ]));
    }

    /**
     * Categories by name.
     *
     * @param  string  ...$names  Their names.
     * @return list<array{id: string, name: string}>
     */
    private static function categories(string ...$names): array
    {
        return array_values(array_map(static fn (string $name): array => ['id' => str_pad($name, 22, 'c'), 'etag' => '"r0a7ea54a73b3f6db414a200cf81fb0ec"', 'name' => $name], $names));
    }

    /**
     * A meeting three hours long.
     *
     * @param  string  $starts  Its start, in UTC, as the API writes it.
     * @return array<string, string>
     */
    private static function meeting(string $starts): array
    {
        $start = new \DateTimeImmutable($starts);

        return ['id' => str_pad($start->format('U'), 22, 'm'), 'etag' => '"r7a137bd51926fef07048d4733357615d"', 'startsAt' => $starts, 'endsAt' => $start->modify('+3 hours')->format('Y-m-d\TH:i:s\Z'), 'day' => $start->format('Y-m-d')];
    }

    /**
     * The three prices, in US dollars, each in minor units or null for none stated.
     *
     * @param  ?int  $member  The member's price.
     * @param  ?int  $nonmember  The nonmember's price.
     * @param  ?int  $materialsFee  The materials fee.
     * @return list<array<string, mixed>>
     */
    private static function prices(?int $member, ?int $nonmember, ?int $materialsFee): array
    {
        $money = static fn (?int $amount): ?array => $amount === null ? null : ['amount' => $amount, 'currency' => 'USD'];

        return PricingLevelAnswers::one($money($member), $money($nonmember), $money($materialsFee));
    }

    /**
     * The panel's fact of this label.
     *
     * @param  EventPanel  $panel  The panel.
     * @param  string  $label  The fact's label.
     * @return array<string, mixed>
     */
    private static function getDetail(EventPanel $panel, string $label): array
    {
        foreach ($panel->details as $detail) {
            if ($detail['label'] === $label) {
                return $detail;
            }
        }
        self::fail('No fact '.$label.'.');
    }
}
