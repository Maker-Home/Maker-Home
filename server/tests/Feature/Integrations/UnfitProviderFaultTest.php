<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\UnfitProviderReports;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\System\StoredLog;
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
 * its provider. The line is the episode's: past the claim it still stands, another reason, another
 * manifest or another acceptance is another line, and a purged line is reported again. The fault is
 * reported by the queue's own read, and by the door, without other work looking.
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

    public function test_one_line_stands_past_the_claim_a_changed_reason_and_a_purged_line_are_each_reported_again(): void
    {
        $provider = $this->enable($this->placeProvider());
        $this->changeManifest($provider->name(), '"1.0.0"', '"3.0.0"');
        $registry = $this->registryLogging();

        $this->lookFor($registry);
        $this->travel(UnfitProviderReports::CLAIM_SECONDS + 1)->seconds();
        $this->lookFor($registry);
        $afterTheClaim = count($this->lines($provider->name()));
        $this->changeManifest($provider->name(), '"3.0.0"', '"4.0.0"');
        $registry = $this->registryLogging();
        $this->lookFor($registry);
        $afterANewReason = count($this->lines($provider->name()));
        // The stored log stamps a line with the moment it is written, so its daily purge is run a day on.
        $this->travel(2)->days();
        $this->app->make(StoredLog::class)->purge(1);
        $purged = count($this->lines($provider->name()));
        $this->lookFor($registry);

        $this->assertSame(1, $afterTheClaim, 'Past the claim the stored line still stands for the fault.');
        $this->assertSame(2, $afterANewReason, 'Another reason is another line.');
        $this->assertSame(0, $purged);
        $this->assertCount(1, $this->lines($provider->name()), 'Once its line is purged, the fault is reported again.');
    }

    public function test_a_provider_that_stops_fitting_again_for_the_same_reason_after_it_was_accepted_is_reported_again(): void
    {
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placeProvider());
        $provider = $this->enable($this->placeProvider());
        $accepted = 'Who messages come from.';
        $edited = 'Who messages come from, edited.';
        $this->changeManifest($provider->name(), $accepted, $edited);
        $this->lookFor($this->registryLogging());
        $first = $this->lines($provider->name());
        $this->changeManifest($provider->name(), $edited, $accepted);
        $this->enable($provider->name(), ProviderState::Closing);
        $this->enable($provider->name());
        $this->changeManifest($provider->name(), $accepted, $edited);
        $this->travel(UnfitProviderReports::CLAIM_SECONDS + 1)->seconds();
        $this->lookFor($this->registryLogging());
        $lines = $this->lines($provider->name());
        $faults = $this->faults();

        $this->assertCount(1, $first);
        $this->assertCount(2, $lines, 'The same reason and the same folder, after an admin changed the provider, is another episode and another line.');
        $this->assertNotContains('logEntry:'.$lines[0], $faults, 'An earlier episode is not the item.');
        $this->assertContains('logEntry:'.$lines[1], $faults, 'The episode now is.');
    }

    public function test_an_unfit_provider_nobody_has_looked_for_is_reported_by_the_faults_queue_and_by_its_door(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'unfit-secret']);
        $this->changeManifest($provider->name(), '"1.0.0"', '"3.0.0"');
        $this->app->instance(LoggerInterface::class, $this->app->make('log'));
        $this->app->forgetInstance(ProviderRegistry::class);

        $first = $this->faults();
        $second = $this->faults();
        $door = $this->sendCall($provider->id, (string) json_encode(['record' => 'r1', 'id' => 'unseen']));

        $lines = $this->lines($provider->name());
        $this->assertCount(1, $lines, 'The fact makes its own item, with no lookup by other work.');
        $this->assertNotContains('logEntry:'.$lines[0], $first, 'Reported by the first read, it is the item from the next.');
        $this->assertContains('logEntry:'.$lines[0], $second);
        $door->assertStatus(404);
    }

    public function test_the_door_reports_an_unfit_provider_whose_calls_it_cannot_take(): void
    {
        $provider = $this->enable($this->placeProvider(), settings: ['signingSecret' => 'unfit-secret']);
        $this->changeManifest($provider->name(), '"1.0.0"', '"3.0.0"');
        $this->app->instance(LoggerInterface::class, $this->app->make('log'));
        $this->app->forgetInstance(ProviderRegistry::class);

        $this->sendCall($provider->id, (string) json_encode(['record' => 'r1', 'id' => 'unseen']))->assertStatus(404);

        $this->assertCount(1, $this->lines($provider->name()), 'A call the door drops leaves the fault seen.');
    }

    /**
     * Change a provider's manifest in its folder, and read the folders again.
     *
     * @param  string  $name  The provider's name.
     * @param  string  $from  The text replaced.
     * @param  string  $to  What replaces it.
     */
    private function changeManifest(string $name, string $from, string $to): void
    {
        $manifest = $this->folders->root.'/'.$name.'/manifest.json';
        $text = (string) file_get_contents($manifest);
        $this->assertStringContainsString($from, $text);
        file_put_contents($manifest, str_replace($from, $to, $text));
        $this->placeProvider(['abilities' => ['carriesText']]);
    }

    /**
     * A registry made afresh, logging to the real log, so its reports reach the stored log.
     */
    private function registryLogging(): ProviderRegistry
    {
        $this->app->instance(LoggerInterface::class, $this->app->make('log'));
        $this->app->forgetInstance(ProviderRegistry::class);

        return $this->app->make(ProviderRegistry::class);
    }

    /**
     * Look for the message transports in use, as other work would, five times.
     *
     * @param  ProviderRegistry  $registry  The registry.
     */
    private function lookFor(ProviderRegistry $registry): void
    {
        foreach (range(1, 5) as $lookup) {
            $registry->ofCapability(Capability::MessageTransport);
        }
    }

    /**
     * The stored error lines that report a provider, oldest first.
     *
     * @param  string  $name  The provider's name.
     * @return list<string> Their ids.
     */
    private function lines(string $name): array
    {
        return array_values(array_map('strval', DB::table('log_entries')->where('level', 'error')
            ->where('context', 'like', '%"'.UnfitProviderReports::PROVIDER.'":"'.$name.'"%')->orderBy('id')->pluck('public_id')->all()));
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
