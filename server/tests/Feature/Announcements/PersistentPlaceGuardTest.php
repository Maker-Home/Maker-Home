<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\Capabilities\MessagePlace;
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
 * The calls that keep an announcement in a persistent place, as the core is handed them (docs/design.md
 * INT-11, INT-12, MSG-12): a plugin that declares the ability and does not implement its calls does not
 * fit; a call to a transport that does not declare it is the core's fault and throws; a transport that
 * throws is a fault answered as unavailable; and a place listed with a most by a transport that does not
 * declare the ability is nonsense.
 */
final class PersistentPlaceGuardTest extends DirectorySyncsTestCase
{
    public function test_a_plugin_that_says_it_keeps_persistent_places_and_cannot_does_not_fit(): void
    {
        $name = $this->folders->place([
            'class' => RecordingTransport::class,
            'services' => RecordingTransport::SERVICES,
            'abilities' => ['carriesChat', 'toSharedPlace', 'keepsPersistentPlaces'],
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        $unfit = $this->plugin($name)->unfit;

        $this->assertSame('It says it can do something its code cannot (keepsPersistentPlaces). Ask its developer for a version that works with this server.', $unfit);
        $this->assertNull($this->keeper(['carriesChat', 'toSharedPlace', 'keepsPersistentPlaces'])->unfit, 'One that implements the calls fits.');
    }

    public function test_a_call_to_a_transport_that_does_not_keep_persistent_places_throws_before_it_is_asked(): void
    {
        $transport = $this->transported($this->keeper(['carriesChat', 'toSharedPlace', 'keepsPlaceMembers']));
        $place = $this->place();
        $this->fake->persistent[$place] = 'Held before.';

        $this->assertFalse($transport->keepsPersistentPlaces());
        try {
            $transport->writePersistentPlace($place, 'Not to be written.');
            $this->fail('The call throws.');
        } catch (\LogicException) {
            $this->assertSame('Held before.', $this->fake->persistent[$place], 'The transport was not asked.');
        }
    }

    public function test_a_transport_that_throws_is_a_fault_answered_as_unavailable(): void
    {
        $chat = $this->keeper(['carriesChat', 'toSharedPlace', 'keepsPersistentPlaces']);
        $transport = $this->transported($chat);
        $this->assertTrue($transport->keepsPersistentPlaces());
        $this->kept->fake = null;

        $answer = $transport->readPersistentPlace('C1');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.readPersistentPlace')->where('plugin_id', $chat->recordId)->count());
    }

    public function test_a_place_listed_with_a_most_by_a_transport_that_does_not_keep_persistent_places_is_nonsense(): void
    {
        $place = $this->place();
        $this->fake->persistent[$place] = '';
        $declaring = $this->transported($this->keeper(['carriesChat', 'toSharedPlace', 'keepsPersistentPlaces']));
        $listed = $declaring->listPostPlaces();
        $poster = $this->keeper(['carriesChat', 'toSharedPlace']);

        $answer = $this->transported($poster)->listPostPlaces();

        $this->assertIsArray($listed);
        $this->assertSame([FakeMessageTransportPlugin::PERSISTENT_MOST], array_map(static fn (MessagePlace $each): ?int => $each->persistentMost, $listed));
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(1, DB::table('plugin_faults')->where('action', 'messageTransportInterface.listPostPlaces')->where('plugin_id', $poster->recordId)->count());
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
