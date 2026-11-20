<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;

/**
 * The sample set loaded again on a database first loaded some days before: three days, ten, forty,
 * seventy and four hundred. Each load ends well and adds what the set has that the database lacks, the
 * events of the coming weeks above all, though memberships have lapsed, items expired and events passed
 * since the load before. The first load is made where the development payment plugin is not listed, and
 * the later ones where it is, as a developer's machine lists it, so that a later load disputes the next
 * term of members whose memberships may have lapsed since. The clock only moves forward, so this class
 * stands alone, runs after the other classes of the sample set, and asserts only what its own loads made.
 *
 * It leaves the run's database a year and more ahead, so it is in the group `sampleSet`, which the default
 * run leaves out: `mh test phpunit integration --group sampleSet`.
 */
#[Group('sampleSet')]
final class SampleSetYearOnTest extends ApiTestCase
{
    /** The days after the first load that a load is run again on, in order. */
    private const array AGES = [3, 10, 40, 70, 400];

    /** The age from whose load on the development payment plugin is listed. */
    private const int PLUGIN_LISTED_FROM = 40;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5e::1']);
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
    }

    public function test_a_load_on_a_database_of_any_age_ends_well_and_adds_the_coming_events(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $days = 0;
        foreach (self::AGES as $age) {
            $this->travel($age - $days)->days();
            $days = $age;
            if ($age === self::PLUGIN_LISTED_FROM) {
                $this->listDevelopmentPlugins();
            }

            [$exit, $output] = $this->runCommand('mh:db:load-samples');

            $this->assertSame(0, $exit, "A load {$age} days after the first: {$output}");
            $this->assertStringContainsString('The sample set loaded in', $output);
            $weeksAhead = SampleSize::small()->weeksAhead;
            $this->assertTrue(DB::table('event_meetings')->where('starts_at', '>', CarbonImmutable::now()->addWeeks($weeksAhead - 1))->exists(), "A load {$age} days after the first adds the events of the coming weeks.");
        }
    }

    /**
     * List the development plugins, as a developer's machine does, and make again the parts that keep the
     * registry they read, as a new process makes them.
     */
    private function listDevelopmentPlugins(): void
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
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
