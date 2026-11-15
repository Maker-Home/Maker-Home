<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Services\Notifications\TextHours;
use App\Support\Notifications\TextSettings;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\StaticSettings;

/**
 * The decent hours texts keep to (docs/design.md NTF-7): read in the organization's time zone, never in
 * UTC, from the first hour up to the last, the first one inside and the last one outside.
 */
final class TextHoursTest extends TestCase
{
    /** A zone five hours behind UTC all year, so no change of the clock moves a case. */
    private const string ZONE_BEHIND_UTC = 'Etc/GMT+5';

    /**
     * Times of day in UTC, today or the next day, with whether a text may be sent then in the zone
     * behind UTC, from 9 to 21.
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: bool}>
     */
    public static function moments(): array
    {
        return [
            'just before the first hour' => [0, 13, 59, false],
            'the first hour' => [0, 14, 0, true],
            'just before the last hour' => [1, 1, 59, true],
            'the last hour' => [1, 2, 0, false],
            'decent in UTC and not in the zone' => [0, 12, 0, false],
            'decent in the zone and not in UTC' => [1, 1, 0, true],
        ];
    }

    #[DataProvider('moments')]
    public function test_a_text_may_be_sent_only_in_the_decent_hours_of_the_organizations_zone(int $days, int $hour, int $minute, bool $decent): void
    {
        $moment = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime($hour, $minute, $minute === 59 ? 59 : 0)->modify("+{$days} days");
        $hours = new TextHours(new StoppedClock($moment), new StaticSettings([
            SystemSettings::ORGANIZATION_TIME_ZONE => self::ZONE_BEHIND_UTC,
            TextSettings::DECENT_FROM => 9,
            TextSettings::DECENT_UNTIL => 21,
        ]));

        $this->assertSame($decent, $hours->decentNow());
    }

    public function test_the_first_hour_is_held_below_the_last_and_the_last_above_the_first(): void
    {
        $until = static fn (): int => 21;
        $from = static fn (): int => 9;

        $this->assertNull(TextSettings::decentFromProblem(20, $until));
        $this->assertNotNull(TextSettings::decentFromProblem(21, $until), 'A first hour at the last never comes.');
        $this->assertNotNull(TextSettings::decentFromProblem(22, $until), 'No window across midnight.');
        $this->assertNotNull(TextSettings::decentFromProblem(24, static fn (): int => 24));
        $this->assertNull(TextSettings::decentUntilProblem(10, $from));
        $this->assertNotNull(TextSettings::decentUntilProblem(9, $from));
        $this->assertNotNull(TextSettings::decentUntilProblem(8, $from), 'No window across midnight.');
        $this->assertNotNull(TextSettings::decentUntilProblem(25, $from));
        $this->assertNotNull(TextSettings::decentUntilProblem('21', $from));
    }
}
