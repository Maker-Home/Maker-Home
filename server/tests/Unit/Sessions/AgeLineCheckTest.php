<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\AgeLine;
use App\Services\People\PersonAgeService;
use App\Services\Sessions\AgeLineCheck;
use App\Support\CarbonClock;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use App\Support\Refusal;
use App\Support\Sessions\AgeLines;
use PHPUnit\Framework\TestCase;
use Tests\Support\StaticSettings;

/**
 * The check of a session's age lines against the bands: one line a band, each naming its field, youngest first
 * (AGE-4).
 */
final class AgeLineCheckTest extends TestCase
{
    private StaticSettings $settings;

    private AgeLineCheck $check;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new StaticSettings([PeopleSettings::AGE_BANDS => [0, 16, 18], PeopleSettings::TIME_ZONE => 'Etc/UTC']);
        $this->check = new AgeLineCheck(new PersonAgeService(new CarbonClock, $this->settings), $this->settings);
    }

    public function test_lines_for_the_ages_the_bands_start_at_are_taken(): void
    {
        $lines = $this->check->check([
            ['fromAge' => 16, 'line' => AgeLine::WithGuardian],
            ['fromAge' => 0, 'line' => AgeLine::NotAtAll],
        ]);

        $this->assertInstanceOf(AgeLines::class, $lines);
        $this->assertSame([0 => AgeLine::NotAtAll, 16 => AgeLine::WithGuardian], $lines->all());
        $this->assertSame(AgeLine::Alone, $lines->lineFor(18));
        $none = $this->check->check([]);
        $this->assertInstanceOf(AgeLines::class, $none);
        $this->assertSame([], $none->all());
    }

    public function test_a_line_for_an_age_that_starts_no_band_is_refused_and_names_its_field(): void
    {
        $refusal = $this->check->check([
            ['fromAge' => 0, 'line' => AgeLine::NotAtAll],
            ['fromAge' => 12, 'line' => AgeLine::WithGuardian],
        ]);

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::AgeBandUnknown, $refusal->code);
        $this->assertSame(['whoCanCome.ageLines.1.fromAge'], array_keys($refusal->fields));
        $this->assertStringContainsString('0, 16, 18', $refusal->message);
    }

    public function test_a_band_given_two_lines_is_refused_and_names_the_second(): void
    {
        $refusal = $this->check->check([
            ['fromAge' => 16, 'line' => AgeLine::WithGuardian],
            ['fromAge' => 16, 'line' => AgeLine::Alone],
        ]);

        $this->assertInstanceOf(Refusal::class, $refusal);
        $this->assertSame(RefusalCode::InvalidArgument, $refusal->code);
        $this->assertSame(['whoCanCome.ageLines.1.fromAge'], array_keys($refusal->fields));
    }

    public function test_a_refusal_names_the_field_the_lines_were_sent_in(): void
    {
        $unknown = $this->check->check([['fromAge' => 12, 'line' => AgeLine::NotAtAll]], 'ageLines');
        $twice = $this->check->check([['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 0, 'line' => AgeLine::Alone]], 'ageLines');

        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertInstanceOf(Refusal::class, $twice);
        $this->assertSame(['ageLines.0.fromAge'], array_keys($unknown->fields));
        $this->assertSame(['ageLines.1.fromAge'], array_keys($twice->fields));
    }

    public function test_not_at_all_is_stricter_than_with_a_guardian_which_is_stricter_than_alone(): void
    {
        $this->assertTrue(AgeLine::NotAtAll->isStricterThan(AgeLine::WithGuardian));
        $this->assertTrue(AgeLine::WithGuardian->isStricterThan(AgeLine::Alone));
        $this->assertFalse(AgeLine::WithGuardian->isStricterThan(AgeLine::WithGuardian));
        $this->assertFalse(AgeLine::Alone->isStricterThan(AgeLine::NotAtAll));
    }

    public function test_every_band_has_a_line_youngest_first_and_one_with_none_reads_alone(): void
    {
        $every = $this->check->forEveryBand(new AgeLines([16 => AgeLine::WithGuardian]));

        $this->assertEquals([
            ['band' => new AgeBand(0, 16), 'line' => AgeLine::Alone],
            ['band' => new AgeBand(16, 18), 'line' => AgeLine::WithGuardian],
            ['band' => new AgeBand(18, null), 'line' => AgeLine::Alone],
        ], $every);
    }

    public function test_the_bands_are_read_as_the_setting_gives_them_when_asked(): void
    {
        $lines = new AgeLines([0 => AgeLine::NotAtAll, 16 => AgeLine::WithGuardian]);
        $this->assertInstanceOf(Refusal::class, $this->check->check([['fromAge' => 12, 'line' => AgeLine::NotAtAll]]));

        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 12, 18]);

        $this->assertInstanceOf(AgeLines::class, $this->check->check([['fromAge' => 12, 'line' => AgeLine::NotAtAll]]));
        $this->assertInstanceOf(Refusal::class, $this->check->check([['fromAge' => 16, 'line' => AgeLine::Alone]]));
        $this->assertEquals([
            ['band' => new AgeBand(0, 12), 'line' => AgeLine::NotAtAll],
            ['band' => new AgeBand(12, 18), 'line' => AgeLine::Alone],
            ['band' => new AgeBand(18, null), 'line' => AgeLine::Alone],
        ], $this->check->forEveryBand($lines), 'A band added reads alone, and a line for an age that starts no band now is left out.');
    }
}
