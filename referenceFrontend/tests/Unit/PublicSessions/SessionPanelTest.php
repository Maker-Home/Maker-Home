<?php

declare(strict_types=1);

namespace Tests\Unit\PublicSessions;

use App\ApiClient\Money;
use App\ApiClient\Session;
use App\Enums\CalendarTone;
use App\Http\Controllers\Public\Sessions\SessionPanel;
use App\Support\Ids;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The words of a session's page, from readSession's answer (App\Http\Controllers\Public\Sessions\SessionPanel):
 * the first mark and the categories after it, the facts, the line of its areas, what it asks, a
 * move, a canceling and the end, which of the sides or the one line is drawn, and each price in words,
 * the one the caller pays being the one the server names.
 */
final class SessionPanelTest extends TestCase
{
    public function test_a_price_is_free_for_nothing_an_amount_with_its_currency_and_none_where_none_is_stated(): void
    {
        $this->assertSame('Free', SessionPanel::price(new Money(0, 'USD')));
        $this->assertSame('$35.00', SessionPanel::price(new Money(3500, 'USD')));
        $this->assertSame('3,500 JPY', SessionPanel::price(new Money(3500, 'JPY')));
        $this->assertNull(SessionPanel::price(null));
    }

    public function test_a_class_is_marked_by_its_first_category_and_the_next_two_follow_plain(): void
    {
        $panel = self::panel(['categories' => self::categories('One', 'Two', 'Three', 'Four')]);

        $this->assertSame(['One', CalendarTone::Teaching, ['Two', 'Three']], [$panel->mark, $panel->tone, $panel->marks]);
    }

    public function test_an_event_with_no_category_is_marked_by_its_type(): void
    {
        $this->assertSame(['Class', CalendarTone::Teaching], [self::panel(['categories' => []])->mark, self::panel(['categories' => []])->tone]);
        $general = self::panel(['type' => 'event', 'categories' => []]);
        $this->assertSame(['Event', CalendarTone::Plain, []], [$general->mark, $general->tone, $general->marks]);
    }

    public function test_an_event_nobody_registers_for_is_a_drop_in_says_no_sign_up_and_just_come(): void
    {
        $panel = self::panel(['registration' => 'none', 'seats' => ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null], 'categories' => self::categories('One', 'Two', 'Three')]);

        $this->assertSame(['Drop-in', CalendarTone::Open, ['One', 'Two']], [$panel->mark, $panel->tone, $panel->marks]);
        $this->assertSame(['label' => 'Seats', 'value' => 'No sign-up needed', 'attention' => false], self::getDetail($panel, 'Seats'));
        $this->assertNotContains('Price', array_column($panel->details, 'label'), 'A session nobody registers for has no price to pay.');
        $this->assertFalse($panel->sides);
        $this->assertSame(SessionPanel::JUST_COME, $panel->line);
    }

    public function test_times_are_shown_in_the_organizations_zone(): void
    {
        $panel = SessionPanel::of(self::session(self::times('2030-01-03T02:30:00Z')), new \DateTimeZone('America/New_York'));

        $this->assertSame(['Wed 2 January', '9:30 pm to 12:30 am'], $panel->details[0]['value']);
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
        $this->assertSame(['Area one', '1 Sample Street, Unit 2, Sample City, FL 33600, US'], self::panel(['place' => ['type' => 'area', 'area' => ['id' => str_repeat('r', Ids::LENGTH), 'etag' => '"rb12b7158cfbad877174a04d8969cacda"', 'name' => 'Area one'], 'address' => $address, 'words' => null]])->details[1]['value']);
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

        $canceled = self::panel(['registration' => 'none', 'move' => ['movedAt' => '2030-01-01T00:00:00Z', 'reason' => 'Painting.'], 'cancellation' => ['canceledAt' => '2030-01-01T00:00:00Z', 'reason' => 'Snow.']]);
        $this->assertSame(['Canceled: Snow.', false, null], [$canceled->notice, $canceled->sides, $canceled->line]);

        $over = self::panel(['over' => true]);
        $this->assertSame(['This session is over.', false, null], [$over->notice, $over->sides, $over->line]);
    }

    public function test_a_session_for_members_offers_joining_to_a_caller_outside_it_with_no_price_they_do_not_pay(): void
    {
        $visitor = self::panel(['audience' => 'members', 'pricingLevels' => self::prices(2000, 3500, null)]);
        $this->assertSame([true, true, null, '$20.00'], [$visitor->outside, $visitor->sides, $visitor->line, $visitor->memberPrice]);
        $this->assertSame(['When', 'Location', 'Length', 'Member price', 'Who can come', 'Seats'], array_column($visitor->details, 'label'), 'No Price.');
        $this->assertSame('Members', $visitor->who[0]);

        $missing = ['registration' => null, 'mayRegister' => false, 'missing' => ['code' => 'audienceExcludes', 'words' => 'This event is for members.'], 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false];
        $this->assertTrue(self::panel(['audience' => 'members', 'yours' => $missing])->outside, 'A person signed in whom the server says it is not for.');
        $this->assertFalse(self::panel(['audience' => 'members', 'priceFor' => 'member', 'yours' => [...$missing, 'mayRegister' => true, 'missing' => null]])->outside, 'A member.');
        $this->assertFalse(self::panel(['audience' => 'members', 'registration' => 'none'])->forWalkIn(self::session(['audience' => 'members']))->outside, 'A walk-in code lifts it.');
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
     * The panel of a session, in UTC.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private static function panel(array $fields = []): SessionPanel
    {
        return SessionPanel::of(self::session($fields), new \DateTimeZone('UTC'));
    }

    public function test_a_person_waiting_reads_how_a_seat_that_opens_is_given_out_and_anyone_else_until_when_it_is_for_the_waiting_list(): void
    {
        $zone = new \DateTimeZone('UTC');
        $entry = ['id' => str_repeat('w', Ids::LENGTH), 'etag' => '"r87335453b9a18cabcc50bc2a621aba2c"', 'session' => ['id' => str_repeat('e', Ids::LENGTH), 'etag' => '"r243e39a8d8890283701ffc07c2711880"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'waiting',
            'person' => null, 'position' => 1, 'offerExpiresAt' => null, 'offerShared' => null, 'createdAt' => null, 'endedAt' => null];
        $yours = ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => $entry, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false];
        $until = (new \DateTimeImmutable('now', $zone))->setTime(23, 59);

        $everyone = SessionPanel::of(self::session(['yours' => $yours, 'waitlistMode' => 'everyone']), $zone);
        $inTurn = SessionPanel::of(self::session(['yours' => $yours, 'waitlistMode' => 'inTurn']), $zone);
        $reserved = SessionPanel::of(self::session(['seats' => ['limit' => 8, 'left' => 1, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => $until->format('Y-m-d\TH:i:s\Z')]]), $zone);

        $this->assertSame('When a seat opens, everyone waiting is told and the first to sign up has it.', $everyone->waitlist);
        $this->assertSame('When a seat opens, it is offered to the next in line.', $inTurn->waitlist);
        $this->assertSame('A seat is open for the waiting list until 11:59 pm.', $reserved->waitlist);
        $this->assertNull(SessionPanel::of(self::session(), $zone)->waitlist);
    }

    /**
     * readSession's answer: a class of three hours in an area, for everyone, that people register for here.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private static function session(array $fields = []): Session
    {
        return Session::fromArray(C::given([
            'id' => str_repeat('e', Ids::LENGTH),
            'etag' => '"r243e39a8d8890283701ffc07c2711880"', 'title' => 'Sample class', 'description' => 'A sample class.', 'type' => 'class',
            'program' => ['id' => str_repeat('p', Ids::LENGTH), 'etag' => '"r243e39a8d8890283701ffc07c2711881"', 'name' => 'Sample class'], 'categories' => self::categories('One'), 'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => str_repeat('r', Ids::LENGTH), 'etag' => '"rb12b7158cfbad877174a04d8969cacda"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            ...self::times('2030-01-02T18:00:00Z'),
            'registration' => 'here', 'seats' => ['limit' => 8, 'left' => 8, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => self::prices(0, 4000, null), 'priceFor' => 'nonmember', 'asks' => [], 'ageLines' => [],
            'agreementsAsked' => false, 'over' => false, 'move' => null, 'cancellation' => null,
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'registrationClosesHoursBefore' => 0], 'yours' => null,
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
        return array_values(array_map(static fn (string $name): array => ['id' => ContractAnswers::id($name, 'c'), 'etag' => '"r0a7ea54a73b3f6db414a200cf81fb0ec"', 'name' => $name], $names));
    }

    /**
     * A session's times, three hours long.
     *
     * @param  string  $starts  Its start, in UTC, as the API writes it.
     * @return array{startsAt: string, endsAt: string, startsOn: string}
     */
    private static function times(string $starts): array
    {
        $start = new \DateTimeImmutable($starts);

        return ['startsAt' => $starts, 'endsAt' => $start->modify('+3 hours')->format('Y-m-d\TH:i:s\Z'), 'startsOn' => $start->format('Y-m-d')];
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
     * @param  SessionPanel  $panel  The panel.
     * @param  string  $label  The fact's label.
     * @return array<string, mixed>
     */
    private static function getDetail(SessionPanel $panel, string $label): array
    {
        foreach ($panel->details as $detail) {
            if ($detail['label'] === $label) {
                return $detail;
            }
        }
        self::fail('No fact '.$label.'.');
    }
}
