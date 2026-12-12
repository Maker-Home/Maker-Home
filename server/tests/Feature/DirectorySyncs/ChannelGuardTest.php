<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The calls that keep a channel's members, as the core is handed them (docs/design.md INT-11, INT-12,
 * INT-15, SLK-1): a plugin that declares the ability and does not implement its calls does not fit; a
 * call to a transport that does not declare it is the core's fault and throws; and a transport that
 * throws is a fault answered as unavailable.
 */
final class ChannelGuardTest extends DirectorySyncsTestCase
{
    public function test_a_plugin_that_says_it_keeps_channels_members_and_cannot_does_not_fit(): void
    {
        $abilities = ['carriesChat', 'managesChatChannelMembers'];
        $name = $this->folders->place([
            ...RecordingTransport::placedWith($abilities),
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        $unfit = $this->plugin($name)->unfit;

        $this->assertSame('It says it can do something its code cannot (managesChatChannelMembers). Ask its developer for a version that works with this server.', $unfit);
        $this->assertNull($this->keeper()->unfit, 'One that implements the calls fits.');
    }

    public function test_a_call_to_a_transport_that_does_not_keep_channels_members_throws_before_it_is_asked(): void
    {
        $poster = $this->transported($this->keeper(['carriesChat', 'postsToDestinations']));

        $this->assertFalse($poster->managesChatChannelMembers());
        $this->expectException(\LogicException::class);
        $poster->removeMember($this->channelId(), 'U0');
    }

    public function test_a_transport_that_throws_is_a_fault_answered_as_unavailable(): void
    {
        $chat = $this->keeper();
        $transport = $this->transported($chat);
        $this->kept->fake = null;

        $result = $transport->listMembers('C1', null);

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.listMembers')->where('plugin_id', $chat->recordId)->count());
    }

    /**
     * A transport as the core is handed it.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function transported(InstalledPlugin $plugin): GuardedMessageTransportPlugin
    {
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(GuardedMessageTransportPlugin::class, $transport);

        return $transport;
    }
}
