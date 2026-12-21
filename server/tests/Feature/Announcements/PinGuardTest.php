<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\DirectorySyncs\DirectorySyncsTestCase;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The calls that keep an announcement in a pinned destination, as the core is handed them (docs/design.md
 * INT-11, INT-12, MSG-12): a plugin that declares the ability and does not implement its calls does not
 * fit; a call to a transport that does not declare it is the core's fault and throws; a transport that
 * throws is a fault answered as unavailable; and a destination listed with a most by a transport that does not
 * declare the ability is nonsense.
 */
final class PinGuardTest extends DirectorySyncsTestCase
{
    public function test_a_plugin_that_says_it_keeps_persistent_places_and_cannot_does_not_fit(): void
    {
        $name = $this->folders->place([
            'class' => RecordingTransport::class,
            'services' => RecordingTransport::SERVICES,
            'abilities' => ['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions'],
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        $unfit = $this->plugin($name)->unfit;

        $this->assertSame('It says it can do something its code cannot (managesChatChannelDescriptions). Ask its developer for a version that works with this server.', $unfit);
        $this->assertNull($this->keeper(['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions'])->unfit, 'One that implements the calls fits.');
    }

    public function test_a_call_to_a_transport_that_does_not_keep_persistent_places_throws_before_it_is_asked(): void
    {
        $transport = $this->transported($this->keeper(['carriesChat', 'postsToDestinations', 'managesChatChannelMembers']));
        $destination = $this->channelId();
        $this->fake->descriptions[$destination] = 'Held before.';

        $this->assertFalse($transport->managesChatChannelDescriptions());
        try {
            $transport->setDescription($destination, 'Not to be written.');
            $this->fail('The call throws.');
        } catch (\LogicException) {
            $this->assertSame('Held before.', $this->fake->descriptions[$destination], 'The transport was not asked.');
        }
    }

    public function test_a_transport_that_throws_is_a_fault_answered_as_unavailable(): void
    {
        $chat = $this->keeper(['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions']);
        $transport = $this->transported($chat);
        $this->assertTrue($transport->managesChatChannelDescriptions());
        $this->kept->fake = null;

        $result = $transport->getDescription('C1');

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.getDescription')->where('plugin_id', $chat->recordId)->count());
    }

    public function test_a_place_listed_with_a_most_by_a_transport_that_does_not_keep_persistent_places_is_nonsense(): void
    {
        $destination = $this->channelId();
        $this->fake->descriptions[$destination] = '';
        $declaring = $this->transported($this->keeper(['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions']));
        $listed = $declaring->listDestinations();
        $poster = $this->keeper(['carriesChat', 'postsToDestinations']);

        $result = $this->transported($poster)->listDestinations();

        $this->assertInstanceOf(MessageDestinationList::class, $listed);
        $this->assertSame([FakeMessageTransportPlugin::DESCRIPTION_MOST], array_map(static fn (MessageDestination $each): ?int => $each->descriptionMaxLength, $listed->destinations));
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.listDestinations')->where('plugin_id', $poster->recordId)->count());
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
