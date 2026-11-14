<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\Capability;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\UnfitProviderReports;
use App\Services\Queues\Facts\SystemFaults;
use App\Support\Integrations\InstalledProvider;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * A provider in use that does not fit is one fault while it holds (docs/design.md INT-12, SEC-25, LOG-5,
 * QUE-3): however often the core looks for providers, one line at error is reported, which the system
 * faults queue shows as one item while the provider stays so, and not again as a line of its own; the
 * item leaves once an admin accepts the folder.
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
