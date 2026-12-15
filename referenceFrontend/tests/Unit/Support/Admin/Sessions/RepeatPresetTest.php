<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Sessions;

use App\Support\Admin\Sessions\MonthlyRepeat;
use App\Support\Admin\Sessions\RepeatPreset;
use App\Support\Admin\Sessions\RepeatStart;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The words of Repeat's choices for a day typed (docs/design.md EVT-15): each choice's words for a day
 * the page fills in as a start is typed (public/assets/formFits.js, which fills them the same way) are its
 * words drawn for that day, so the words do not change when script takes over.
 */
final class RepeatPresetTest extends TestCase
{
    public function test_each_choices_words_for_a_day_typed_are_its_words_drawn_for_that_day(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $month = CarbonImmutable::now($zone)->modify('first day of next month')->setTime(18, 0);
        while ((int) $month->format('t') !== 31) {
            $month = $month->modify('first day of next month');
        }

        foreach ([10, 25, 29] as $day) {
            $start = RepeatStart::of($month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day), $zone);
            foreach ([...RepeatPreset::cases(), ...MonthlyRepeat::cases()] as $choice) {
                if ($choice->onDay() === null || ! RepeatStart::takes($start, $choice->fit())) {
                    continue;
                }
                $this->assertSame($choice->words($start), self::filled($choice->onDay(), $start), $choice->name.' on day '.$day);
            }
        }
    }

    /**
     * A choice's words for a day as the page fills them.
     *
     * @param  string  $onDay  The words with their marks.
     * @param  RepeatStart  $start  The day.
     */
    private static function filled(string $onDay, RepeatStart $start): string
    {
        $places = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth'];

        return str_replace(
            ['{weekday}', '{day}', '{place}', '{month}'],
            [$start->local->format('l'), (string) $start->day, $places[$start->place] ?? '', $start->local->format('F')],
            $onDay,
        );
    }
}
