<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Integrations\GuardedImportSourcePlugin;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\SettingsStore;
use App\Support\ActedBy;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\Tests\RecordedAccount;
use Plugins\WildApricot\Tests\RecordedPause;
use Plugins\WildApricot\Tests\SteppingClock;
use Plugins\WildApricot\Tests\WildApricotImportSourceTest;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\ApiTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Imports\RecordedImportSource;
use Tests\Support\Imports\RecordedSources;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * A development site and a test run never write the source's roll (docs/design.md OPS-6, MIG-42): with
 * the plugin's real class behind the registry and the guard, both of its keys set, writing turned on,
 * and an item out of step, neither the hourly job nor a direct call sends anything unless
 * `MH_ENVIRONMENT` is exactly `production`: unset, empty, `local`, `testing`, an unknown name or a
 * misspelling never writes; each is refused with `realSystemInDevelopment` before the plugin is asked, and a transport
 * that keeps every request it is given holds none. Read as `production`, the same reaches the account,
 * faked. The clock is stopped.
 */
final class SourceRollDevelopmentGuardTest extends SourceRollWritesTestCase
{
    /** The member in force at the account. */
    private const int MEMBER = 101;

    /** The tables where a secret could be kept by mistake: the audit trail, the stored log, the faults and the runs. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'plugin_faults', 'import_runs'];

    private RecordedSources $sources;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sources = new RecordedSources;
        $this->swap(RecordedSources::class, $this->sources);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/WildApricot/manifest.json')), true, 8, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->useSource(['class' => RecordedImportSource::class, 'abilities' => $manifest['abilities'], 'devModeReadsOnly' => true]);
    }

    public function test_a_development_site_and_a_test_run_refuse_every_write_before_any_request(): void
    {
        $today = $this->billingToday();
        [$person] = $this->switched(MembershipTermDays::after($today, 10), (string) self::MEMBER);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test of the guard.', ActedBy::person($this->people->person())));
        $this->assertContains($person->public_id, $this->itemIds());

        $this->writing(true);
        foreach ([null, '', 'local', 'testing', 'staging', 'dev', 'Local', 'PRODUCTION', ' production', 'production '] as $variable) {
            $http = new Factory;
            $http->preventStrayRequests();
            $http->fake(static fn (Request $request): mixed => Factory::response('', 500));
            $this->standRealPluginOn($http);
            $this->inEnvironment($variable);

            $direct = $this->guarded()->writeMembership(RollWrite::notInForce((string) self::MEMBER, null), $person->public_id);
            $this->runJob();

            $named = $variable === null ? 'unset' : "'{$variable}'";
            $this->assertInstanceOf(Refusal::class, $direct, "A direct call is refused where MH_ENVIRONMENT is {$named}.");
            $this->assertSame(RefusalCode::RealSystemInDevelopment, $direct->code);
            $this->assertCount(0, $http->recorded(), "Nothing is sent where MH_ENVIRONMENT is {$named}, by the job or the call.");
            $this->assertContains($person->public_id, $this->itemIds());
        }
    }

    public function test_production_reaches_the_account_by_the_job_and_by_a_direct_call(): void
    {
        $today = $this->billingToday();
        $account = new RecordedAccount;
        $clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $account->hold(RecordedAccount::contact(self::MEMBER, 'Ada', $clock->now(), 7, ['Renewal due' => RecordedAccount::renewalDue($clock->now()->modify('+20 days'))]));
        [$person] = $this->switched(MembershipTermDays::after($today, 10), (string) self::MEMBER);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test of the guard.', ActedBy::person($this->people->person())));
        $this->standRealPluginOn($account->http, $clock);
        $this->inEnvironment('production');
        $this->writing(true);
        $before = array_map(static fn (string $table): int => (int) DB::table($table)->max('id'), self::LEAK_TABLES);

        $this->runJob();

        $writes = $account->writes();
        $this->assertCount(1, $writes, 'The job wrote the account.');
        $this->assertSame(['Id' => self::MEMBER, 'MembershipEnabled' => false], ApiTestCase::withoutTags($writes[0]->data()));
        $this->assertInstanceOf(RollWritten::class, $this->guarded()->writeMembership(RollWrite::notInForce((string) self::MEMBER, null), $person->public_id), 'A direct call reaches it too.');
        foreach (self::LEAK_TABLES as $index => $table) {
            $rows = (string) json_encode(DB::table($table)->where('id', '>', $before[$index])->get());
            $this->assertFalse(str_contains($rows, RecordedAccount::WRITE_KEY) || str_contains($rows, 'recorded-write-token-'), "The key to write, or its token, is kept in {$table}.");
        }
    }

    public function test_production_with_nothing_stored_for_the_setting_sends_nothing(): void
    {
        $today = $this->billingToday();
        [$person] = $this->switched(MembershipTermDays::after($today, 10), (string) self::MEMBER);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($person, 'A test of the guard.', ActedBy::person($this->people->person())));
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake(static fn (Request $request): mixed => Factory::response('', 500));
        $this->standRealPluginOn($http);
        $this->inEnvironment('production');
        $this->assertSame([], $this->app->make(SettingsStore::class)->storedOf([BillingSwitchSettings::WRITES_ENABLED]), 'Nothing is stored for the setting.');

        $this->runJob();
        $direct = $this->guarded()->writeMembership(RollWrite::notInForce((string) self::MEMBER, null), $person->public_id);

        $this->assertCount(0, $http->recorded(), 'Writing is off by default: nothing is sent.');
        $this->assertInstanceOf(Refusal::class, $direct);
        $this->assertSame(RefusalCode::Unavailable, $direct->code);
        $this->assertContains($person->public_id, $this->itemIds());
    }

    public function test_a_plugin_used_in_its_dev_mode_of_reading_alone_never_writes_even_read_as_production(): void
    {
        $http = new Factory;
        $http->preventStrayRequests();
        $http->fake(static fn (Request $request): mixed => Factory::response('', 500));
        $this->standRealPluginOn($http);
        $this->inEnvironment('production');
        $made = $this->guarded();
        $plugin = $this->source;
        $readingAlone = new InstalledPlugin($plugin->manifest, $plugin->id, $plugin->state, $plugin->recordId, null, $plugin->manifestHash, false, null, true, null);
        $inner = new RecordedImportSource(new PluginContext($plugin->name(), new PluginSettings([]), new MemoryPluginStore), $this->sources);

        $refused = new GuardedImportSourcePlugin($this->app->make(PluginGuard::class), $readingAlone, $inner, $this->app->make(RuntimeEnvironment::class), $this->app->make(PluginFaults::class), $this->app->make(SettingsReader::class))
            ->writeMembership(RollWrite::notInForce((string) self::MEMBER, null), 'person-id');

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $refused->code);
        $this->assertCount(0, $http->recorded());
        $this->assertSame($plugin->name(), $made->plugin()->name());
    }

    public function test_a_write_is_never_asked_of_a_source_that_does_not_declare_it(): void
    {
        $this->inEnvironment('production');
        $this->writing(true);
        $plugin = $this->source;
        $manifest = PluginManifest::read((string) json_encode([...json_decode((string) file_get_contents(base_path('plugins/WildApricot/manifest.json')), true, 8, JSON_THROW_ON_ERROR), 'name' => $plugin->name(), 'abilities' => ['readsPeople', 'readsMemberships']], JSON_THROW_ON_ERROR), $plugin->name());
        $undeclared = new InstalledPlugin($manifest, $plugin->id, $plugin->state, $plugin->recordId, null);
        $inner = new RecordedImportSource(new PluginContext($plugin->name(), new PluginSettings([]), new MemoryPluginStore), $this->sources);

        $this->expectException(\LogicException::class);
        new GuardedImportSourcePlugin($this->app->make(PluginGuard::class), $undeclared, $inner, $this->app->make(RuntimeEnvironment::class), $this->app->make(PluginFaults::class), $this->app->make(SettingsReader::class))
            ->writeMembership(RollWrite::notInForce((string) self::MEMBER, null), 'person-id');
    }

    /**
     * Stand the plugin's real class, both keys and the map set, behind the test's plugin, over a transport.
     *
     * @param  Factory  $http  The transport, faked.
     * @param  ?SteppingClock  $clock  The account's clock; one of its own when null.
     */
    private function standRealPluginOn(Factory $http, ?SteppingClock $clock = null): void
    {
        $clock ??= new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->sources->hold($this->source->name(), new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings(['apiKey' => RecordedAccount::KEY, 'writeApiKey' => RecordedAccount::WRITE_KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]), new MemoryPluginStore),
            new AccountApi($http, $clock, new RecordedPause($clock)),
        ));
    }

    /**
     * The source as the registry hands it, guarded.
     */
    private function guarded(): GuardedImportSourcePlugin
    {
        $guarded = $this->app->make(PluginRegistry::class)->importSource($this->source);
        $this->assertInstanceOf(GuardedImportSourcePlugin::class, $guarded);

        return $guarded;
    }
}
