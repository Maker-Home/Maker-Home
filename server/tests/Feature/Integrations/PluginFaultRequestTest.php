<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Integrations\PluginFaultType;
use App\Enums\LogContextKey;
use App\Services\Integrations\PluginFaults;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\DB;

/**
 * A plugin's fault names the request it happened in (docs/design.md INT-11, ADM-4), in a process that
 * outlives one request: a worker takes job after job, each with a Context of its own, while the
 * registry that holds the faults is kept for the whole process.
 */
final class PluginFaultRequestTest extends IntegrationsTestCase
{
    public function test_a_fault_in_a_later_job_names_that_jobs_request_and_not_the_first_ones(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $faults = $this->app->make(PluginFaults::class);
        $first = $this->ids->next()->value;
        $later = $this->ids->next()->value;
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $first);
        $faults->record($plugin, 'messageTransportInterface.send', PluginFaultType::TimedOut, 'First job '.$first);

        // As a worker does between two jobs: a new Context, hydrated from the next job's payload.
        $this->app->forgetScopedInstances();
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $later);
        $faults->record($plugin, 'messageTransportInterface.send', PluginFaultType::TimedOut, 'Later job '.$later);

        $this->assertSame($first, DB::table('plugin_faults')->where('summary', 'First job '.$first)->value('request_id'));
        $this->assertSame($later, DB::table('plugin_faults')->where('summary', 'Later job '.$later)->value('request_id'), 'The later job\'s fault names its own request.');
    }
}
