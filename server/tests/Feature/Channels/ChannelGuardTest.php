<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The calls that keep a channel's members, as the core is handed them (docs/design.md INT-11, INT-12,
 * INT-15, SLK-1): a plugin that declares the ability and does not implement its calls does not fit; a
 * call to a transport that does not declare it is the core's fault and throws; a change asked of a
 * transport that is history only is refused before it is asked; and a transport that throws is a fault
 * answered as unavailable.
 */
final class ChannelGuardTest extends ChannelsTestCase
{
    public function test_a_plugin_that_says_it_keeps_channels_members_and_cannot_does_not_fit(): void
    {
        $abilities = ['carriesChat', 'keepsPlaceMembers'];
        $name = $this->folders->place([
            ...RecordingTransport::placedWith($abilities),
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        $unfit = $this->plugin($name)->unfit;

        $this->assertSame('It says it can do something its code cannot (keepsPlaceMembers). Ask its developer for a version that works with this server.', $unfit);
        $this->assertNull($this->keeper()->unfit, 'One that implements the calls fits.');
    }

    public function test_a_call_to_a_transport_that_does_not_keep_channels_members_throws_before_it_is_asked(): void
    {
        $poster = $this->transported($this->keeper(['carriesChat', 'toSharedPlace']));

        $this->assertFalse($poster->keepsPlaceMembers());
        $this->expectException(\LogicException::class);
        $poster->removePlaceMember($this->place(), 'U0');
    }

    public function test_a_change_asked_of_a_transport_that_is_history_only_is_refused_before_it_is_asked(): void
    {
        $chat = $this->keeper();
        $administration = $this->app->make(PluginAdministration::class);
        $past = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($chat, PluginState::HistoryOnly)));
        $this->assertInstanceOf(InstalledPlugin::class, $past);
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($past, PluginWork::Past);
        $this->assertInstanceOf(GuardedMessageTransportPlugin::class, $transport);
        $place = $this->place(['U1']);

        $removed = $transport->removePlaceMember($place, 'U1');
        $added = $transport->addPlaceMembers($place, ['U2']);

        $this->assertInstanceOf(Refusal::class, $removed);
        $this->assertSame(RefusalCode::Unavailable, $removed->code);
        $this->assertInstanceOf(Refusal::class, $added);
        $this->assertSame(0, $this->kept->removals + $this->kept->additionCalls, 'The plugin is not asked.');
        $this->assertSame(['U1'], $this->fake->places[$place]['members']);
    }

    public function test_a_transport_that_throws_is_a_fault_answered_as_unavailable(): void
    {
        $chat = $this->keeper();
        $transport = $this->transported($chat);
        $this->kept->fake = null;

        $answer = $transport->listPlaceMembers('C1', null);

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.listPlaceMembers')->where('plugin_id', $chat->recordId)->count());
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
