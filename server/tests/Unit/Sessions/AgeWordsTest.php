<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Sessions\AgeLine;
use App\Support\People\AgeBand;
use App\Support\Sessions\AgeWords;
use PHPUnit\Framework\TestCase;

/**
 * A session's age lines in the short words a person reads on the calendar and the session's page (AGE-4).
 */
final class AgeWordsTest extends TestCase
{
    public function test_the_youngest_bands_shut_out_read_as_the_age_from_which_a_person_may_come(): void
    {
        $this->assertSame(['Ages 16 and up'], AgeWords::of(self::bands([0, 16], [AgeLine::NotAtAll, AgeLine::Alone])));
        $this->assertSame(['Ages 18 and up'], AgeWords::of(self::bands([0, 13, 18], [AgeLine::NotAtAll, AgeLine::NotAtAll, AgeLine::Alone])));
    }

    public function test_a_band_that_needs_a_guardian_says_so_by_its_ages(): void
    {
        $this->assertSame(['Ages 13 and up', 'Ages 16 and 17 come with a guardian'], AgeWords::of(self::bands([0, 13, 16, 18], [AgeLine::NotAtAll, AgeLine::Alone, AgeLine::WithGuardian, AgeLine::Alone])));
        $this->assertSame(['Under 18 come with a guardian'], AgeWords::of(self::bands([0, 18], [AgeLine::WithGuardian, AgeLine::Alone])));
        $this->assertSame(['Ages 13 to 17 come with a guardian'], AgeWords::of(self::bands([0, 13, 18], [AgeLine::Alone, AgeLine::WithGuardian, AgeLine::Alone])));
        $this->assertSame(['Age 17 comes with a guardian'], AgeWords::of(self::bands([0, 17, 18], [AgeLine::Alone, AgeLine::WithGuardian, AgeLine::Alone])));
        $this->assertSame(['Ages 65 and up come with a guardian'], AgeWords::of(self::bands([0, 65], [AgeLine::Alone, AgeLine::WithGuardian])));
        $this->assertSame(['Everyone attends with a guardian'], AgeWords::of(self::bands([0], [AgeLine::WithGuardian])));
    }

    public function test_bands_that_come_alone_say_nothing_and_a_band_shut_out_above_an_open_one_says_it_is_not_for_them(): void
    {
        $this->assertSame([], AgeWords::of(self::bands([0, 13, 18], [AgeLine::Alone, AgeLine::Alone, AgeLine::Alone])));
        $this->assertSame(['Not for ages 18 and up'], AgeWords::of(self::bands([0, 18], [AgeLine::Alone, AgeLine::NotAtAll])));
        $this->assertSame(['Not open to any age'], AgeWords::of(self::bands([0, 18], [AgeLine::NotAtAll, AgeLine::NotAtAll])));
        $this->assertSame([], AgeWords::of([]));
    }

    /**
     * Bands that start at the ages given, the last with no end, each with its line.
     *
     * @param  list<int>  $starts  Where each band starts, youngest first.
     * @param  list<AgeLine>  $lines  Each band's line.
     * @return list<array{band: AgeBand, line: AgeLine}>
     */
    private static function bands(array $starts, array $lines): array
    {
        $bands = [];
        foreach ($starts as $place => $from) {
            $bands[] = ['band' => new AgeBand($from, $starts[$place + 1] ?? null), 'line' => $lines[$place]];
        }

        return $bands;
    }
}
