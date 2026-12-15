<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ChatChannelMemberChange;
use App\Enums\Integrations\ChatChannelNotCreated;
use App\Enums\Integrations\PluginState;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\DirectorySyncs\DirectorySync;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\DirectorySyncs\DirectorySyncWriting;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The directory syncs (docs/design.md SLK-4, D96, D288, INT-15): the one way one is made, found, listed,
 * changed and deleted.
 *
 * A channel is made a directory sync at a chat transport in use that keeps the members of its channels, for a
 * set of people that can be chosen now. It is a channel the transport lists, which the transport's own
 * account then joins, or one the transport makes, private or not. A channel is synced once at a
 * transport: making one takes a lock of the transport's that the transaction holds, and the table holds
 * the rule too. Changing one changes the set of people it follows and nothing else: the channel is the
 * transport's, and another channel is another directory sync. Deleting one leaves everyone in the channel
 * where they are; its working rows go with it.
 */
final readonly class DirectorySyncs
{
    /** The most pages of a transport's channels read to find the one asked for. */
    public const int MOST_CHANNEL_PAGES = 50;

    /** How long making a channel waits for another made at the same transport, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  PeopleSets  $sets  Whether a set can be chosen.
     * @param  NamedLock  $locks  Keeps two makings at one transport apart.
     * @param  CursorPager  $pager  Pages the list.
     * @param  DirectorySyncMemberMarks  $marks  A channel's working rows of its members.
     * @param  DirectorySyncMarks  $syncs  A channel's last run.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PeopleSets $sets,
        private NamedLock $locks,
        private CursorPager $pager,
        private DirectorySyncMemberMarks $marks,
        private DirectorySyncMarks $syncs,
    ) {}

    /**
     * The directory sync an id names; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?DirectorySync
    {
        return DirectorySync::query()->where('public_id', $publicId)->first();
    }

    /**
     * Every directory sync, the first made first.
     *
     * @return list<DirectorySync>
     */
    public function all(): array
    {
        return array_values(DirectorySync::query()->orderBy('id')->get()->all());
    }

    /**
     * One page of the directory syncs, by their channels' names.
     *
     * @param  PageRequest  $page  The page.
     * @param  ?PeopleSetKey  $set  Only those that follow this set; null for any.
     * @param  ?string  $recordId  Only those whose set names this plan or role; null for any.
     * @return Page<DirectorySync>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?PeopleSetKey $set, ?string $recordId): Page|Refusal
    {
        /** @var Page<DirectorySync>|Refusal */
        return $this->pager->page($this->listQuery($set, $recordId), $page);
    }

    /**
     * A directory sync's channel in the list as {@see self::page()} gives it, from the same query: the directory
     * syncs on either side, its channel and the total. One the filter does not keep holds its channel and is not
     * in the list.
     *
     * @param  DirectorySync  $channel  The directory sync.
     * @param  ?PeopleSetKey  $set  Only those that follow this set; null for any.
     * @param  ?string  $recordId  Only those whose set names this record; null for any.
     * @return Neighbors<DirectorySync>
     */
    public function neighbors(DirectorySync $channel, ?PeopleSetKey $set, ?string $recordId): Neighbors
    {
        /** @var Neighbors<DirectorySync> */
        return $this->pager->neighbors($this->listQuery($set, $recordId), $channel);
    }

    /**
     * The public ids of the directory syncs at a transport among some of its channels.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  list<string>  $channelIds  The channels' ids there.
     * @return array<string, string> The directory sync's public id, by the channel's id there.
     */
    public function atChatChannels(int $pluginRecordId, array $channelIds): array
    {
        if ($channelIds === []) {
            return [];
        }
        $found = [];
        foreach (DirectorySync::query()->where('plugin_id', $pluginRecordId)->whereIn('channel_reference', $channelIds)->get(['public_id', 'channel_reference']) as $channel) {
            $found[$channel->channel_reference] = $channel->public_id;
        }

        return $found;
    }

    /**
     * How many directory syncs follow people at a transport.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     */
    public function countAt(int $pluginRecordId): int
    {
        return DirectorySync::query()->where('plugin_id', $pluginRecordId)->count();
    }

    /**
     * The chat transport a directory sync is at, as installed now; null where it is installed no more.
     *
     * @param  DirectorySync  $channel  The channel.
     */
    public function pluginOf(DirectorySync $channel): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $channel->plugin_id) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Who a set is, in words a person reads: "members", "members on the plan Monthly".
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    public function peopleWords(PeopleSetChoice $set): string
    {
        $name = $this->sets->recordName($set);

        return match ($set->key) {
            PeopleSetKey::OnPlan => $name === null ? $set->key->words() : 'members on the plan '.$name,
            PeopleSetKey::RoleHolders => $name === null ? $set->key->words() : 'the holders of the role '.$name,
            PeopleSetKey::CertificationHolders => $name === null ? $set->key->words() : 'the holders of the certification '.$name,
            PeopleSetKey::SessionRegistrants => $name === null ? $set->key->words() : 'the people registered for '.$name,
            PeopleSetKey::CompletedProgram => $name === null ? $set->key->words() : 'the people who completed '.$name,
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace, PeopleSetKey::SessionMembers, PeopleSetKey::Instructors, PeopleSetKey::ProgramRegistrants => $set->key->words(),
        };
    }

    /**
     * Make a channel a directory sync, inside the caller's transaction: one the transport lists, which its own
     * account joins, or one it makes.
     *
     * @param  DirectorySyncWriting  $writing  What is asked for.
     * @return DirectorySync|Refusal A refusal with code `unknownReference` naming `pluginId` for a
     *                               transport that is not an installed chat transport, or `peopleSet` for
     *                               a set that cannot be chosen; `chatTransportOff` for one that
     *                               is off; `channelNotSyncable` for one that does not keep its
     *                               channels' members, a channel it does not list, or one it may not
     *                               join; `channelAlreadySynced` for a channel that is synced
     *                               already; `channelNameTaken` for a name a channel there has, or
     *                               one it would not make a channel with; `unavailable` when it
     *                               cannot be asked now.
     */
    public function create(DirectorySyncWriting $writing): DirectorySync|Refusal
    {
        $plugin = $this->registry->find($writing->pluginId);
        if ($plugin === null || $plugin->recordId === null || $plugin->manifest->capability !== Capability::MessageTransportInterface) {
            return self::unknownReference('pluginId', 'No chat plugin has that id.');
        }
        if ($plugin->state !== PluginState::InUse) {
            return new Refusal(RefusalCode::ChatTransportOff, "You can't sync a {$plugin->name()} channel while the {$plugin->name()} plugin is disabled.", 'A plugin that is off is handed nothing (INT-15), and a directory sync is new work.');
        }
        if (! $this->sets->choosable($writing->peopleSet)) {
            return self::unknownReference('peopleSet', 'That set of people, or the plan or role it names, is not on record.');
        }
        $transport = $this->registry->messageTransport($plugin);
        if ($transport instanceof Refusal) {
            return self::unavailable($plugin);
        }
        if (! $transport->managesChatChannelMembers()) {
            return new Refusal(RefusalCode::ChannelNotSyncable, "You can't sync a {$plugin->name()} channel: the {$plugin->name()} plugin does not add or remove people in channels.", 'The plugin does not declare managesChatChannelMembers (SLK-1).');
        }
        if (! $this->locks->acquireForTransaction('directorySyncs.at.'.$plugin->recordId, self::LOCK_WAIT_SECONDS)) {
            return self::unavailable($plugin);
        }
        if ($writing->channelId !== null && $this->isSynced($plugin->recordId, $writing->channelId)) {
            return self::alreadySynced();
        }
        $channelId = $writing->channelId === null ? $this->make($plugin, $transport, (string) $writing->channelName, $writing->channelPrivate) : $this->join($plugin, $transport, $writing->channelId);
        if ($channelId instanceof Refusal) {
            return $channelId;
        }
        if ($this->isSynced($plugin->recordId, $channelId->id)) {
            return self::alreadySynced();
        }
        $channel = new DirectorySync;
        $channel->plugin_id = $plugin->recordId;
        $channel->channel_reference = $channelId->id;
        $channel->channel_name = $channelId->name;
        $channel->channel_private = $channelId->private;
        $channel->people_set = $writing->peopleSet->key;
        $channel->people_set_record = $writing->peopleSet->recordId;
        $channel->save();

        return $channel;
    }

    /**
     * Change the set of people a directory sync follows, inside the caller's transaction. The channel, its
     * name and its privacy stay, and so do its working rows: the next run reads the new set and adds and
     * removes by it.
     *
     * @param  DirectorySync  $channel  The directory sync.
     * @param  PeopleSetChoice  $set  The set it follows now.
     * @return DirectorySync|Refusal A refusal with code `unknownReference` naming `peopleSet` for a set that
     *                               cannot be chosen, and nothing changed.
     */
    public function change(DirectorySync $channel, PeopleSetChoice $set): DirectorySync|Refusal
    {
        if (! $this->sets->choosable($set)) {
            return self::unknownReference('peopleSet', 'That set of people, or the plan or role it names, is not on record.');
        }
        $channel->people_set = $set->key;
        $channel->people_set_record = $set->recordId;
        $channel->save();

        return $channel;
    }

    /**
     * Delete a directory sync, inside the caller's transaction: the channel and everyone in it stay,
     * and nobody is added or removed any more.
     *
     * @param  DirectorySync  $channel  The channel.
     */
    public function delete(DirectorySync $channel): void
    {
        $this->marks->forgetChannel($channel->id);
        $this->syncs->forget($channel->id);
        $channel->delete();
    }

    /**
     * The refusal of a reference to something that is not there, or is not the caller's, answered the
     * same (SEC-10).
     *
     * @param  string  $field  The field that names it.
     * @param  string  $why  What is not there.
     */
    public static function unknownReference(string $field, string $why): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'Something this names is not there.', 'The chat plugin, the set of people or the plan or role it names was not found.', [$field => $why]);
    }

    /**
     * The refusal of a transport that cannot be asked now.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     */
    public static function unavailable(InstalledPlugin $plugin): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin cannot be reached now. Try again shortly.", 'The chat plugin could not be asked, or answered that it cannot be asked now.');
    }

    /**
     * The list of directory syncs, as a page of it and a directory sync's neighbors both read it: by the
     * channel's name, then by row key, which is total and holds no null.
     *
     * @param  ?PeopleSetKey  $set  Only those that follow this set; null for any.
     * @param  ?string  $recordId  Only those whose set names this record; null for any.
     * @return Builder<Model> The pager takes any model's query.
     */
    private function listQuery(?PeopleSetKey $set, ?string $recordId): Builder
    {
        $query = DirectorySync::query();
        if ($set !== null) {
            $query->where('people_set', $set->value);
        }
        if ($recordId !== null) {
            $query->where('people_set_record', $recordId);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('channel_name')->orderBy('id');

        return $ordered;
    }

    /**
     * Whether a channel at a transport is synced already.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  string  $channelId  The channel's id there.
     */
    private function isSynced(int $pluginRecordId, string $channelId): bool
    {
        return DirectorySync::query()->where('plugin_id', $pluginRecordId)->where('channel_reference', $channelId)->exists();
    }

    /**
     * The refusal of a channel that is synced already.
     */
    private static function alreadySynced(): Refusal
    {
        return new Refusal(RefusalCode::ChannelAlreadySynced, 'You can\'t sync a channel twice. Change the directory it follows on its page instead.', 'A directory sync exists for this channel at the plugin.', ['channelId' => 'Synced already.']);
    }

    /**
     * Find a channel the transport lists and have its own account join it.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  GuardedMessageTransportPlugin  $transport  It, guarded.
     * @param  string  $placeId  The channel's id there.
     */
    private function join(InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, string $placeId): MessageDestination|Refusal
    {
        $found = null;
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_CHANNEL_PAGES && $found === null; $pages++) {
            $page = $transport->listChatChannels($cursor);
            if ($page instanceof Refusal) {
                return self::unavailable($plugin);
            }
            foreach ($page->destinations as $channelId) {
                if ($channelId->id === $placeId) {
                    $found = $channelId;
                }
            }
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        if ($found === null) {
            return new Refusal(RefusalCode::ChannelNotSyncable, "You can't sync that channel: {$plugin->name()} does not list it. Choose one of the channels it lists.", 'The channel is not among those the plugin lists as able to be kept.', ['channelId' => 'Not a channel the plugin keeps.']);
        }
        $joined = $transport->joinChatChannel($found->id);
        if ($joined instanceof Refusal) {
            return self::unavailable($plugin);
        }
        if ($joined === ChatChannelMemberChange::NotAllowed) {
            return new Refusal(RefusalCode::ChannelNotSyncable, "You can't sync that channel until the {$plugin->name()} app is in it. Add the app to the channel in {$plugin->name()}, then try again.", 'The plugin answered that its own account may not join the channel.', ['channelId' => 'The app may not join it.']);
        }

        return $found;
    }

    /**
     * Have the transport make a channel.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  GuardedMessageTransportPlugin  $transport  It, guarded.
     * @param  string  $name  The channel's name.
     * @param  bool  $private  Whether it is private.
     */
    private function make(InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, string $name, bool $private): MessageDestination|Refusal
    {
        $made = $transport->createChatChannel($name, $private);

        return match (true) {
            $made instanceof MessageDestination => $made,
            $made === ChatChannelNotCreated::NameTaken => new Refusal(RefusalCode::ChannelNameTaken, "A channel in {$plugin->name()} already has that name. Choose that channel, or another name.", 'The plugin answered that a channel has the name.', ['channelName' => 'Taken.']),
            $made === ChatChannelNotCreated::NotAllowed => new Refusal(RefusalCode::ChannelNameTaken, "{$plugin->name()} did not allow a channel to be made with that name. Try another name, or make the channel in {$plugin->name()} and choose it.", 'The plugin answered that the name is not taken or a channel may not be made.', ['channelName' => 'Not allowed.']),
            default => self::unavailable($plugin),
        };
    }
}
