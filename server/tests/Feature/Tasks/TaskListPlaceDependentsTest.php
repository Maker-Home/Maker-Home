<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A transport a task list posts to still takes on the task list's posts (docs/design.md INT-15, QUE-4, R213): while
 * a task list that posts has a destination at it, it is not switched off, since a transport that is off posts
 * nothing; once the task list posts elsewhere, or nothing, it may go.
 */
final class TaskListPlaceDependentsTest extends TasksTestCase
{
    public function test_a_transport_a_task_list_posts_to_is_not_switched_off_until_the_task_list_posts_elsewhere(): void
    {
        $manager = $this->manager();
        $transport = $this->transport();
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/goneQuiet', [
            'posting' => ['mode' => 'eachItem', 'destinations' => [['pluginId' => $transport->id->value, 'destination' => 'placeholderChannel']]],
        ], $manager['headers'])->assertStatus(200);

        try {
            $refused = $this->changeState($transport, PluginState::Off);
        } finally {
            $this->callOperationFromRead('PATCH', '/api/v1/taskLists/goneQuiet', ['posting' => ['mode' => 'none', 'destinations' => []]], $manager['headers'])->assertStatus(200);
        }
        $off = $this->changeState($transport, PluginState::Off);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertStringContainsString('The task lists Gone quiet post to destinations at it; change where they post first.', $refused->message);
        $this->assertInstanceOf(InstalledPlugin::class, $off, 'A task list that posts nothing leaves nothing at it.');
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
