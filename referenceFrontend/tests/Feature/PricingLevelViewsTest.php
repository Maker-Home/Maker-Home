<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\CalendarEvent;
use App\Support\Events\PricingLevelChoices;
use App\Support\Events\RosterLine;
use Tests\Feature\Admin\Events\EventsScreenTestCase as Answers;
use Tests\Support\PricingLevelAnswers as Levels;
use Tests\TestCase;

/**
 * The parts of the pages that draw an event's pricing levels (docs/design.md EVT-43): the choice of a level
 * for each person registered, with a level sold out drawn disabled and never left out, and the count of
 * each level above a roster.
 */
final class PricingLevelViewsTest extends TestCase
{
    /**
     * An event offering two levels, the second sold out where asked.
     *
     * @param  bool  $soldOut  Whether the second level is sold out.
     * @param  bool  $several  Whether the server says it offers several.
     */
    private static function event(bool $soldOut, bool $several = true): CalendarEvent
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return CalendarEvent::fromArray(Answers::calendarEvent([
            'priceFor' => 'member',
            'severalPricingLevels' => $several,
            'lowestPrice' => $money(2000),
            'pricingLevels' => [
                Levels::level(Levels::ID, 'Regular', $money(2000), $money(3500), null, ['soldOut' => false]),
                Levels::level('LevelLevelLevelLevel02', 'VIP', $money(6000), $money(8000), $money(1500), ['description' => 'With a kit to take home.', 'soldOut' => $soldOut]),
            ],
        ]));
    }

    public function test_each_person_chooses_a_level_and_a_level_sold_out_is_drawn_disabled_and_marked(): void
    {
        $html = (string) $this->view('public.events.levelChoice', ['event' => self::event(true), 'people' => [[PricingLevelChoices::SELF, 'me'], ['PersonPersonPersonPe02', 'Sample Child']]]);

        $this->assertSame(2, substr_count($html, 'data-testid="eventLevelChoice"'));
        $this->assertStringContainsString('<legend class="form-label">Option for Sample Child</legend>', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevelOf\[self\]" value="'.Levels::ID.'"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/name="pricingLevelOf\[PersonPersonPersonPe02\]" value="LevelLevelLevelLevel02"\s+disabled\b/', $html);
        $this->assertStringContainsString('<span>VIP · $60.00 + $15.00 materials</span>', $html);
        $this->assertStringContainsString('Sold out. With a kit to take home.', $html);
    }

    public function test_an_event_with_one_level_draws_no_choice_and_sends_none(): void
    {
        $event = self::event(false, false);

        $this->assertStringNotContainsString('eventLevelChoice', (string) $this->view('public.events.levelChoice', ['event' => $event, 'people' => [[PricingLevelChoices::SELF, 'me']]]));
        $this->assertSame([], PricingLevelChoices::chosenFor($event, null, [PricingLevelChoices::SELF]));
    }

    public function test_a_choice_starts_on_the_first_level_not_sold_out_and_sends_what_each_person_chose_in_seat_order(): void
    {
        $event = self::event(false);

        $this->assertSame([Levels::ID, 'LevelLevelLevelLevel02'], PricingLevelChoices::chosenFor($event, ['other' => 'LevelLevelLevelLevel02'], [PricingLevelChoices::SELF, 'other']));
        $this->assertSame([], PricingLevelChoices::sentFor(['self' => Levels::ID], [PricingLevelChoices::SELF, 'other']), 'A choice missing for anyone sends none.');
    }

    public function test_the_roster_counts_each_level_with_the_guests_of_the_person_who_brings_them(): void
    {
        $line = static fn (string $id, string $level, int $guests): RosterLine => new RosterLine($id, 'Sample Person', $guests, true, false, null, null, false, false, false, false, false, false, [], null, level: $level);
        $lines = [$line('one', 'Regular', 0), $line('two', 'VIP', 1), $line('three', 'Regular', 0)];

        $html = (string) $this->view('portal.teaching.levelCounts', ['event' => self::event(false), 'lines' => $lines]);

        $this->assertMatchesRegularExpression('#<span data-testid="rosterLevelCount">Regular 2</span> · \s*<span data-testid="rosterLevelCount">VIP 2</span>#', $html);
        $this->assertStringNotContainsString('rosterLevelCounts', (string) $this->view('portal.teaching.levelCounts', ['event' => self::event(false, false), 'lines' => $lines]));
    }
}
