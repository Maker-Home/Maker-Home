<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\Capability;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\UnfitProviderReports;
use App\Services\Queues\Facts\SystemFaults;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\System\AlertHandler;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;

/**
 * A provider in use that does not fit is one fault while it holds (docs/design.md INT-12, SEC-25, LOG-5,
 * QUE-3): however often the core looks for providers, one line at error is reported, which the system
 * faults queue shows as one item while the provider stays so, and not again as a line of its own; the
 * item leaves once an admin accepts the folder. Two providers that do not fit are two alerts, each naming
 * its provider.
 */
final class UnfitProviderFaultTest extends IntegrationsTestCase
{
    public function test_a_provider_in_use_whose_folder_changed_is_one_fault_however_often_it_is_looked_for(): void
    {
        $provider = $this->enable($this->placeProvider());
        $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"3.0.0"', (string) file_get_contents($manifest)));
        $this->placeProvider();
        $this->app->instance(LoggerInterface::class, $this->app->make('log'));
        $this->app->forgetInstance(ProviderRegistry::class);
        $registry = $this->app->make(ProviderRegistry::class);

        foreach (range(1, 5) as $lookup) {
            $this->assertNotContains($provider->name(), array_map(static fn (InstalledProvider $one): string => $one->name(), $registry->ofCapability(Capability::MessageTransport)), "Lookup {$lookup} hands it to nothing.");
        }
        $lines = DB::table('log_entries')->where('level', 'error')
            ->where('context', 'like', '%"'.UnfitProviderReports::PROVIDER.'":"'.$provider->name().'"%')->pluck('public_id')->all();
        $whileUnfit = $this->faults();
        $this->enable($provider->name());
        $accepted = $this->faults();

        $this->assertCount(1, $lines, 'One line however often it is looked for.');
        $this->assertSame(1, count(array_keys($whileUnfit, 'logEntry:'.$lines[0], true)), 'Its line is its item in the system faults queue, once.');
        $this->assertNotContains('logEntry:'.$lines[0], $accepted, 'It leaves once an admin accepts the folder.');
        $this->assertSame(1, DB::table('log_entries')->where('public_id', $lines[0])->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_UNFIT_PROVIDER.'"%')->count());
    }

    public function test_two_providers_that_do_not_fit_are_two_alerts_each_naming_its_provider(): void
    {
        $names = [];
        foreach ([1, 2] as $each) {
            $provider = $this->enable($this->placeProvider());
            $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
            file_put_contents($manifest, str_replace('"1.0.0"', '"3.0.0"', (string) file_get_contents($manifest)));
            $names[] = $provider->name();
        }
        $this->placeProvider();
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(UnfitProviderReports::class);
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->make(ProviderRegistry::class)->ofCapability(Capability::MessageTransport);
        $alerts = new RecordingAlerts;
        $settings = new StaticSettings([SystemSettings::ORGANIZATION_NAME => 'Sample Organization', SystemSettings::ALERT_TRANSPORT => 'h4Tq9ZsLw2RxK7nVb5McJp', SystemSettings::ALERT_PLACE => 'placeholderAlerts', SystemSettings::ALERT_REPEAT_SECONDS => SystemSettings::DEFAULT_ALERT_REPEAT_SECONDS, IntegrationSettings::CALL_SECONDS => 30]);
        $cache = $this->app->make(Cache::class);
        $handler = new AlertHandler(static fn (): StaticSettings => $settings, static fn (): RecordingAlerts => $alerts, static fn (): Cache => $cache, $this->app->make(ClockInterface::class), static fn (): MemoryLogger => new MemoryLogger);

        $reports = array_values(array_filter($log->entries(), static fn (array $line): bool => $line['level'] === 'error' && in_array($line['context'][UnfitProviderReports::PROVIDER] ?? null, $names, true)));
        foreach ($reports as $report) {
            $handler->handle(new LogRecord(new \DateTimeImmutable('now'), 'testing', Level::Error, $report['message'], $report['context']));
        }

        $this->assertCount(2, $reports);
        $abouts = array_column(array_column($reports, 'context'), AlertHandler::ABOUT);
        sort($abouts);
        sort($names);
        $this->assertSame(['provider '.$names[0], 'provider '.$names[1]], $abouts);
        $this->assertCount(2, $alerts->posted, 'The second provider is not taken for a repeat of the first.');
    }

    /**
     * The items of the system faults queue now, each as its kind and record id.
     *
     * @return list<string>
     */
    private function faults(): array
    {
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::SystemFaults)?->reader();
        $this->assertNotNull($reader);

        return array_map(static fn (QueueFact $fact): string => $fact->kind->value.':'.$fact->recordId->value, $reader->items());
    }
}
