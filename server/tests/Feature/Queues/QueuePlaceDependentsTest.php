<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A transport a queue posts to still takes on the queue's posts (docs/design.md INT-15, QUE-4, R213): while
 * a queue that posts has a place at it, it is neither wound down nor switched off, since a transport
 * that takes on no new work posts nothing; once the queue posts elsewhere, or nothing, it may go.
 */
final class QueuePlaceDependentsTest extends QueuesTestCase
{
    public function test_a_transport_a_queue_posts_to_is_neither_wound_down_nor_switched_off_until_the_queue_posts_elsewhere(): void
    {
        $manager = $this->manager();
        $transport = $this->transport();
        $this->callOperation('PATCH', '/api/v1/queues/goneQuiet', [
            'posting' => ['mode' => 'eachItem', 'sharedPlaces' => [['pluginId' => $transport->id->value, 'place' => 'placeholderChannel']]],
        ], $manager['headers'])->assertStatus(200);

        try {
            $refusals = array_map(fn (PluginState $state): InstalledPlugin|Refusal => $this->changeState($transport, $state), [PluginState::Closing, PluginState::HistoryOnly, PluginState::Off]);
        } finally {
            $this->callOperation('PATCH', '/api/v1/queues/goneQuiet', ['posting' => ['mode' => 'none', 'sharedPlaces' => []]], $manager['headers'])->assertStatus(200);
        }
        $closing = $this->changeState($transport, PluginState::Closing);

        foreach ($refusals as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString('post to places at it', $refused->message);
        }
        $this->assertInstanceOf(InstalledPlugin::class, $closing, 'A queue that posts nothing leaves nothing at it.');
        $this->assertSame(PluginState::Closing, $closing->state);
    }

    /**
     * Give a transport a state as an admin would, through the service the operation uses.
     *
     * @param  InstalledPlugin  $transport  The transport.
     * @param  PluginState  $state  The state.
     */
    private function changeState(InstalledPlugin $transport, PluginState $state): InstalledPlugin|Refusal
    {
        $plugin = $this->app->make(PluginRegistry::class)->find($transport->id->value);
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);
        $administration = $this->app->make(PluginAdministration::class);

        return DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state));
    }
}
