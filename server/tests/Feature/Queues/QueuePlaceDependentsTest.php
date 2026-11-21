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
 * a queue that posts has a place at it, it is not switched off, since a transport that is off posts
 * nothing; once the queue posts elsewhere, or nothing, it may go.
 */
final class QueuePlaceDependentsTest extends QueuesTestCase
{
    public function test_a_transport_a_queue_posts_to_is_not_switched_off_until_the_queue_posts_elsewhere(): void
    {
        $manager = $this->manager();
        $transport = $this->transport();
        $this->callOperationFromRead('PATCH', '/api/v1/queues/goneQuiet', [
            'posting' => ['mode' => 'eachItem', 'sharedPlaces' => [['pluginId' => $transport->id->value, 'place' => 'placeholderChannel']]],
        ], $manager['headers'])->assertStatus(200);

        try {
            $refused = $this->changeState($transport, PluginState::Off);
        } finally {
            $this->callOperationFromRead('PATCH', '/api/v1/queues/goneQuiet', ['posting' => ['mode' => 'none', 'sharedPlaces' => []]], $manager['headers'])->assertStatus(200);
        }
        $off = $this->changeState($transport, PluginState::Off);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertStringContainsString('The queues Gone quiet post to places at it; change where they post first.', $refused->message);
        $this->assertInstanceOf(InstalledPlugin::class, $off, 'A queue that posts nothing leaves nothing at it.');
        $this->assertSame(PluginState::Off, $off->state);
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
