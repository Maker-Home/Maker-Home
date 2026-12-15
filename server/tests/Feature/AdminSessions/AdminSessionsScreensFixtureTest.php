<?php

declare(strict_types=1);

namespace Tests\Feature\AdminSessions;

use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Models\Programs\Program;
use Carbon\CarbonImmutable;
use Database\Fixtures\AdminSessionsScreensFixture;
use Tests\Feature\Sessions\SessionsTestCase;

/**
 * The fixture the browser specs of the admins' session screens build with (docs/codingStandards.md,
 * Tests): its area, category and program are in use under the names it answers, the program with both
 * prices; its open night is published, nobody registers for it, it meets two days from the clock on the
 * hour in an area of its own, and a visitor finds it on the public calendar.
 */
final class AdminSessionsScreensFixtureTest extends SessionsTestCase
{
    public function test_its_area_category_and_program_are_in_use_under_the_names_it_answers(): void
    {
        $ground = $this->app->make(AdminSessionsScreensFixture::class)->ground();

        $area = $this->app->make(AreaRepository::class)->find($ground['area']['publicId']);
        $category = $this->app->make(CategoryRepository::class)->find($ground['category']['publicId']);
        $program = $this->app->make(ProgramRepository::class)->find($ground['program']['publicId']);
        $this->assertSame([$ground['area']['name'], false], [$area?->name, $area?->retired]);
        $this->assertSame([$ground['category']['name'], false], [$category?->name, $category?->retired]);
        $this->assertNotNull($program);
        $this->assertSame([$ground['program']['name'], false], [$program->name, $program->retired]);
        $this->assertNotNull($program->pricingLevels[0]->memberPrice);
        $this->assertNotNull($program->pricingLevels[0]->nonmemberPrice);
    }

    public function test_its_open_night_is_published_free_two_days_from_the_clock_and_on_the_public_calendar(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDays(9)->setTime(14, 25));

        $made = $this->app->make(AdminSessionsScreensFixture::class)->openNight();

        $session = $this->fresh($made['event']);
        $this->assertSame(SessionState::Published, $session->state());
        $this->assertSame(SessionRegistration::None, $this->stored(Program::class)->whereKey($session->program_id)->sole()->registration);
        $this->assertStringStartsWith('Open night ', $made['title']);
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->json();
        $this->assertSame(self::iso(CarbonImmutable::now()->utc()->addDays(2)->setTime(14, 0)), $read['startsAt']);
        $this->assertSame(self::iso(CarbonImmutable::now()->utc()->addDays(2)->setTime(17, 0)), $read['endsAt']);
        $this->assertContains($session->public_id, $this->listed($this->span($made['categoryId'], 0, 7)));
    }
}
