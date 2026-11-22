<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Areas\AreaChange;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleAreas;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The sample load finds its own areas wherever an admin moved them. On a database the samples are loaded
 * on, an admin makes an area of their own at the top, moves the sample building under it, makes another
 * wood shop by hand inside the building and retires the sample's, moving its room there; a load a week on
 * and another after it then make no area, tool, piece of hardware or certification again, leave each
 * sample area in use as often as before, and fail no step: the classes of the retired wood shop go on in the one made by hand.
 *
 * The loads a week on take payments, whose locks one transaction around them all would hold out of their
 * order, so what it changes is kept: it leaves the run's database with the building moved and events a week
 * further ahead, so it is in the group `sampleSet`, which the default run leaves out:
 * `mh test phpunit integration --group sampleSet`.
 */
#[Group('sampleSet')]
final class SampleAreasMovedTest extends ApiTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id), 'sampleData');
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    public function test_loads_after_the_building_is_moved_and_a_shop_made_again_by_hand_and_retired_make_nothing_again_and_fail_no_step(): void
    {
        $samples = $this->app->make(SampleAreas::class);
        $areas = $this->app->make(Areas::class);
        $building = $samples->named(SampleSetWords::BUILDING);
        $shop = $samples->named(SampleSetWords::EVENT_AREAS['woodShop']);
        $this->assertNotNull($building);
        $this->assertNotNull($shop);
        $names = self::sampleNames();
        $inUse = $this->inUse($names);
        $this->asSystem(static function () use ($areas, $building, $shop): void {
            $own = self::made($areas->create('Quarry yard', null, null));
            self::made($areas->change(self::made($areas->inUseForUpdate($building->public_id)), new AreaChange(null, true, self::made($areas->inUseForUpdate($own->public_id)), false, null)));
            $byHand = self::made($areas->create($shop->name, self::made($areas->inUseForUpdate($building->public_id)), null));
            self::made($areas->retire(self::made($areas->inUseForUpdate($shop->public_id)), self::made($areas->inUseForUpdate($byHand->public_id))));
        }, 'test:areasByHand');
        $counts = $this->counts();

        $this->travel(1)->weeks();
        foreach ([1, 2] as $load) {
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);
            $this->assertStringNotContainsString('a step failed', $output, "Load {$load} fails no step.");
            $this->assertSame($counts, $this->counts(), "Load {$load} makes no area, tool, piece of hardware or certification again.");
        }
        $this->assertSame($inUse, $this->inUse($names), 'Each sample area is in use as often as before, the wood shop made by hand in place of the retired one.');
        $this->assertSame($building->id, $samples->named(SampleSetWords::BUILDING)?->id, 'The moved building is still the sample\'s.');
    }

    /**
     * The name of every area the samples make.
     *
     * @return list<string>
     */
    private static function sampleNames(): array
    {
        $names = [SampleSetWords::SITE, AccessBenchFixture::LASER_ROOM, ...array_values(SampleSetWords::EVENT_AREAS)];
        foreach (AccessBenchFixture::PLACES as $name => $inside) {
            array_push($names, $name, ...array_keys($inside));
        }

        return array_values(array_unique($names));
    }

    /**
     * How many areas of each name are in use.
     *
     * @param  list<string>  $names  The names.
     * @return array<string, int>
     */
    private function inUse(array $names): array
    {
        $counts = [];
        foreach ($names as $name) {
            $counts[$name] = (new Area)->newQuery()->where('name', $name)->whereNull('retired_at')->count();
        }

        return $counts;
    }

    /**
     * How many areas, tools, pieces of hardware and certifications there are.
     *
     * @return list<int>
     */
    private function counts(): array
    {
        return [(new Area)->newQuery()->count(), (new Tool)->newQuery()->count(), (new Hardware)->newQuery()->count(), (new Certification)->newQuery()->count()];
    }

    /**
     * An area the areas' service made, changed or found.
     *
     * @param  Area|Refusal|null  $answer  What it answered.
     */
    private static function made(Area|Refusal|null $answer): Area
    {
        self::assertInstanceOf(Area::class, $answer);

        return $answer;
    }

    /**
     * Do some work as the system, with a cause.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @param  string  $cause  What the trail names as its cause.
     * @return TResult
     */
    private function asSystem(\Closure $work, string $cause): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: $cause), $work);
    }
}
