<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Areas\Area;
use App\Models\Memberships\Plan;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleAreas;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The sample load knows its own areas: with an area of a sample area's name made beforehand at the top,
 * and another inside an area of the test's own, the access bench and the sample load make the sample
 * area under the sample site, build its room and tools, the plan that grants it and the certification
 * managed from it on that one, and leave the other two as they were, with nothing of the samples naming
 * them; a second load adds no area and no tool. What the test writes is undone after it, so no other
 * test finds its areas.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleAreasTest extends ApiTestCase
{
    /** The sample area whose name the test's two areas take. */
    private const string NAME = 'Wood shop';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
    }

    #[\Override]
    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[Group('slow')]
    public function test_areas_of_a_sample_areas_name_outside_the_sample_site_are_never_taken_for_the_samples_or_changed(): void
    {
        $areas = $this->app->make(Areas::class);
        [$atTop, $inside] = $this->asSystem(function () use ($areas): array {
            $own = self::made($areas->create('Quarry yard', null, null));
            $atTop = self::made($areas->create(self::NAME, null, null));
            $inside = self::made($areas->create(self::NAME, $areas->inUseForUpdate($own->public_id), null));

            return [$atTop, $inside];
        });
        $strangers = [$atTop->id, $inside->id];
        $before = (new Area)->newQuery()->whereIn('id', $strangers)->orderBy('id')->get()->map(static fn (Area $area): array => $area->getAttributes())->all();

        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);

        $samples = $this->app->make(SampleAreas::class);
        $site = $samples->site();
        $wood = $samples->named(self::NAME);
        $this->assertNotNull($site);
        $this->assertNotNull($wood);
        $this->assertNotContains($wood->id, $strangers, 'The load made its own.');
        $chain = $wood->chain()->areas;
        $this->assertSame($site->id, array_last($chain)?->id, 'Its own is under the sample site.');
        $rooms = (new Area)->newQuery()->where('parent_id', $wood->id)->pluck('id')->all();
        $this->assertCount(count(AccessBenchFixture::PLACES[self::NAME]), $rooms, 'Its room is inside it.');
        $this->assertSame(count(AccessBenchFixture::PLACES[self::NAME]['Wood room']), (new Tool)->newQuery()->whereIn('area_id', $rooms)->count(), 'Its tools are in its room.');
        $plan = (new Plan)->newQuery()->where('name', SampleSetWords::PLANS['weekdayDaytime'][0])->orderBy('id')->first();
        $this->assertNotNull($plan);
        $granted = array_map(static fn (Area $area): int => $area->id, $this->app->make(PlanAccessLimits::class)->areasOf([$plan])[$plan->id] ?? []);
        $this->assertSame([$wood->id], $granted, 'The plan grants the sample\'s own.');
        $this->assertSame($wood->id, $this->app->make(Certifications::class)->named(CertificationSamples::CERTIFICATIONS['woodSafety'][0])?->area_id, 'The certification is managed from it.');

        $this->assertEquals($before, (new Area)->newQuery()->whereIn('id', $strangers)->orderBy('id')->get()->map(static fn (Area $area): array => $area->getAttributes())->all(), 'The other two are as they were.');
        foreach ($this->references() as [$table, $column]) {
            $this->assertSame(0, DB::table($table)->whereIn($column, $strangers)->count(), "Nothing in {$table} names them.");
        }

        $counts = [(new Area)->newQuery()->count(), (new Tool)->newQuery()->count()];
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertSame($counts, [(new Area)->newQuery()->count(), (new Tool)->newQuery()->count()], 'A second load adds no area and no tool.');
    }

    /**
     * Every column of the database that refers to an area, as its table and its name.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function references(): array
    {
        $rows = DB::select("SELECT cl.relname AS name, att.attname AS col FROM pg_constraint c JOIN pg_class cl ON cl.oid = c.conrelid JOIN pg_attribute att ON att.attrelid = c.conrelid AND att.attnum = ANY (c.conkey) WHERE c.contype = 'f' AND c.confrelid = 'areas'::regclass");
        $this->assertNotSame([], $rows);
        $found = [];
        foreach ($rows as $row) {
            $columns = (array) $row;
            $found[] = [(string) $columns['name'], (string) $columns['col']];
        }

        return $found;
    }

    /**
     * An area the areas' service made.
     *
     * @param  Area|Refusal  $answer  What it answered.
     */
    private static function made(Area|Refusal $answer): Area
    {
        self::assertInstanceOf(Area::class, $answer);

        return $answer;
    }

    /**
     * Do some work as the system.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
