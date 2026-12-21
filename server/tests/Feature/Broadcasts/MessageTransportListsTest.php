<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinations;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\DirectorySyncs\KeepingTransport;
use Tests\Support\DirectorySyncs\KeptChatChannels;
use Tests\Support\Integrations\FakeMessageTransportPlugin;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The lists a broadcast's or an announcement's form draws its choices from (docs/design.md MSG-4, MSG-12,
 * INT-13): the message transports that are on and fit, by name, with the channels each carries now, which
 * asks no transport anything; and the destinations a post may go to at one transport, which asks it now,
 * through the plugin guard, so a transport that fails is answered unavailable. Both are for a holder of
 * the permission to write a broadcast.
 */
final class MessageTransportListsTest extends BroadcastsTestCase
{
    public function test_each_transport_on_and_fitting_is_listed_by_name_with_the_channels_it_carries_now_and_one_off_is_not(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $emailOnly = $this->placeTransport(['carriesEmail']);
        $off = $this->placeOff(['carriesChat', 'postsToDestinations']);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $emailOnly->id->value);

        $items = $this->callOperation('GET', '/api/v1/messageTransports?limit=200', headers: $as)->assertStatus(200)->json('items');

        $listed = [];
        foreach ($items as $item) {
            $listed[$item['name']] = [$item['pluginId'], $item['channels']];
        }
        $this->assertSame([$this->transport->id->value, ['text', 'chatChannel']], $listed[$this->transport->name()] ?? null, 'Email goes by the transport the setting names, so this one carries text and posts now.');
        $this->assertSame([$emailOnly->id->value, ['email']], $listed[$emailOnly->name()] ?? null);
        $this->assertArrayNotHasKey($off->name(), $listed, 'A transport that is off is not listed.');
        $names = array_keys($listed);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'The list is by name.');
    }

    public function test_the_list_of_transports_asks_no_transport_its_places_and_costs_the_same_statements_however_many_it_has(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $this->callOperation('GET', '/api/v1/messageTransports', headers: $as)->assertStatus(200);
        $few = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/messageTransports', headers: $as)->assertStatus(200));
        $this->outbox->destinations[$this->transport->name()] = array_map(static fn (int $at): MessageDestination => new MessageDestination("placeholder-destination-{$at}", "Placeholder destination {$at}", false), range(1, 20));

        $many = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/messageTransports', headers: $as)->assertStatus(200));

        $this->assertSame($few, $many);
        $this->assertSame(0, $this->outbox->destinationsAsked, 'No transport is asked its destinations.');
    }

    public function test_the_places_of_a_transport_are_listed_as_it_names_them_a_page_at_a_time(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $this->outbox->destinations[$this->transport->name()] = [new MessageDestination('placeholder-one', 'First placeholder', false), new MessageDestination('placeholder-two', 'Second placeholder', true)];
        $path = '/api/v1/messageTransports/'.$this->transport->id->value.'/destinations';

        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertSame([['destination' => 'placeholder-one', 'name' => 'First placeholder', 'private' => false, 'pinMaxLength' => null]], self::withoutTags($first->json('items')));
        $this->assertSame([['destination' => 'placeholder-two', 'name' => 'Second placeholder', 'private' => true, 'pinMaxLength' => null]], self::withoutTags($second->json('items')));
        $this->assertNull($second->json('nextCursor'));
        $this->assertSame(2, $this->outbox->destinationsAsked, 'The transport is asked at each call.');
    }

    public function test_a_place_of_a_transport_that_keeps_persistent_places_is_listed_with_its_most(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $kept = new KeptChatChannels;
        $kept->fake = new FakeMessageTransportPlugin($this->app->make(ClockInterface::class));
        $kept->fake->chatChannels = ['C0PERSISTENT' => ['name' => 'notices', 'private' => false, 'members' => []], 'C0POSTED' => ['name' => 'shop-news', 'private' => false, 'members' => []]];
        $kept->fake->descriptions = ['C0PERSISTENT' => ''];
        $this->swap(KeptChatChannels::class, $kept);
        $name = $this->folders->place(['class' => KeepingTransport::class, 'services' => [], 'abilities' => ['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $administration = $this->app->make(PluginAdministration::class);
        $keeper = DB::transaction(fn (): mixed => $administration->changeState($this->findByName($name), PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $keeper);

        $items = $this->callOperation('GET', '/api/v1/messageTransports/'.$keeper->id->value.'/destinations', headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([['destination' => 'C0PERSISTENT', 'name' => 'notices', 'private' => false, 'pinMaxLength' => FakeMessageTransportPlugin::DESCRIPTION_MOST], ['destination' => 'C0POSTED', 'name' => 'shop-news', 'private' => false, 'pinMaxLength' => null]], self::withoutTags($items));
    }

    public function test_a_transport_that_fails_is_answered_unavailable_one_off_is_not_found_and_one_with_no_places_lists_none(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $emailOnly = $this->placeTransport(['carriesEmail']);
        $off = $this->placeOff(['carriesChat', 'postsToDestinations']);
        $this->outbox->destinationsThrow = true;

        $this->callOperation('GET', '/api/v1/messageTransports/'.$this->transport->id->value.'/destinations', headers: $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->callOperation('GET', '/api/v1/messageTransports/'.$off->id->value.'/destinations', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/messageTransports/'.$emailOnly->id->value.'/destinations', headers: $as)->assertStatus(200)->assertExactJson(['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->assertSame(1, $this->outbox->destinationsAsked, 'A transport that does not post to destinations is asked nothing.');
    }

    /**
     * @param  list<mixed>  $answer  What the transport answers: a list its contract does not allow.
     */
    #[DataProvider('answersThatDoNotFit')]
    public function test_an_answer_of_places_that_does_not_fit_is_the_transport_s_fault_answered_unavailable(array $answer): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView]);
        $faults = static fn (InstalledPlugin $plugin): int => DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->where('action', 'messageTransportInterface.listDestinations')->where('type', 'nonsense')->count();
        $before = $faults($this->transport);
        $this->outbox->destinationsAnswer = $answer;

        $this->callOperation('GET', '/api/v1/messageTransports/'.$this->transport->id->value.'/destinations', headers: $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame($before + 1, $faults($this->transport));
    }

    /**
     * Lists of destinations a transport may not answer: more than the most, one destination twice, and something that is not a destination.
     *
     * @return array<string, array{0: list<mixed>}>
     */
    public static function answersThatDoNotFit(): array
    {
        return [
            'more than the most' => [array_map(static fn (int $at): MessageDestination => new MessageDestination("placeholder-{$at}", "Placeholder {$at}", false), range(1, MessageDestinations::MOST_LISTED + 1))],
            'one destination twice' => [[new MessageDestination('placeholder-one', 'One', false), new MessageDestination('placeholder-one', 'One again', false)]],
            'not a destination' => [['placeholder-one']],
        ];
    }

    public function test_both_lists_need_the_permission_to_view_message_transports_and_a_credential(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesBroadcastView]);
        $destinations = '/api/v1/messageTransports/'.$this->transport->id->value.'/destinations';

        $this->callOperation('GET', '/api/v1/messageTransports', headers: $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'messages.messageTransport.view');
        $this->callOperation('GET', $destinations, headers: $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'messages.messageTransport.view');
        $this->callOperation('GET', '/api/v1/messageTransports')->assertStatus(401);
        $this->callOperation('GET', $destinations)->assertStatus(401);
        $this->assertSame(0, $this->outbox->destinationsAsked);
    }

    /**
     * Destination a message transport of the test's own and leave it off, with the registry made again.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    private function placeOff(array $abilities): InstalledPlugin
    {
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->findByName($name);
    }

    /**
     * An installed plugin by its name.
     *
     * @param  string  $name  The name.
     */
    private function findByName(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin is named {$name}.");
    }

    /**
     * How many statements a call made.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $call();

        return $count - $before;
    }
}
