<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PlaceNotCreated;
use App\Enums\Integrations\PluginWork;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Channels\AutomaticChannel;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Channels\AutomaticChannelWriting;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The automatic channels (docs/design.md SLK-4, D96, D288, INT-15): the one way one is made, found, listed
 * and deleted.
 *
 * A channel is made automatic at a chat transport in use that keeps the members of its channels, for a
 * set of people that can be chosen now. It is a channel the transport lists, which the transport's own
 * account then joins, or one the transport makes, private or not. A channel is automatic once at a
 * transport: making one takes a lock of the transport's that the transaction holds, and the table holds
 * the rule too. Deleting one leaves everyone in the channel where they are; its working rows go with it.
 */
final readonly class AutomaticChannels
{
    /** The most pages of a transport's channels read to find the one asked for. */
    public const int MOST_PLACE_PAGES = 50;

    /** How long making a channel waits for another made at the same transport, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  PeopleSets  $sets  Whether a set can be chosen.
     * @param  NamedLock  $locks  Keeps two makings at one transport apart.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ChannelMemberMarks  $marks  A channel's working rows of its members.
     * @param  ChannelSyncMarks  $syncs  A channel's last run.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PeopleSets $sets,
        private NamedLock $locks,
        private CursorPager $pager,
        private ChannelMemberMarks $marks,
        private ChannelSyncMarks $syncs,
    ) {}

    /**
     * The automatic channel an id names; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?AutomaticChannel
    {
        return AutomaticChannel::query()->where('public_id', $publicId)->first();
    }

    /**
     * Every automatic channel, the first made first.
     *
     * @return list<AutomaticChannel>
     */
    public function all(): array
    {
        return array_values(AutomaticChannel::query()->orderBy('id')->get()->all());
    }

    /**
     * One page of the automatic channels, by name.
     *
     * @param  PageRequest  $page  The page.
     * @param  ?PeopleSetKey  $set  Only those that follow this set; null for any.
     * @param  ?string  $recordId  Only those whose set names this plan or role; null for any.
     * @return Page<AutomaticChannel>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?PeopleSetKey $set, ?string $recordId): Page|Refusal
    {
        $query = AutomaticChannel::query();
        if ($set !== null) {
            $query->where('people_set', $set->value);
        }
        if ($recordId !== null) {
            $query->where('people_set_record', $recordId);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('name')->orderBy('id');

        /** @var Page<AutomaticChannel>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The public ids of the automatic channels at a transport among some of its channels.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  list<string>  $places  The channels' ids there.
     * @return array<string, string> The automatic channel's public id, by the channel's id there.
     */
    public function atPlaces(int $pluginRecordId, array $places): array
    {
        if ($places === []) {
            return [];
        }
        $found = [];
        foreach (AutomaticChannel::query()->where('plugin_id', $pluginRecordId)->whereIn('place', $places)->get(['public_id', 'place']) as $channel) {
            $found[$channel->place] = $channel->public_id;
        }

        return $found;
    }

    /**
     * How many automatic channels follow people at a transport.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     */
    public function countAt(int $pluginRecordId): int
    {
        return AutomaticChannel::query()->where('plugin_id', $pluginRecordId)->count();
    }

    /**
     * The chat transport an automatic channel is at, as installed now; null where it is installed no more.
     *
     * @param  AutomaticChannel  $channel  The channel.
     */
    public function pluginOf(AutomaticChannel $channel): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $channel->plugin_id) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * The name of the plan or role a set names; null for a set that names none, or one not on record.
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    public function recordName(PeopleSetChoice $set): ?string
    {
        return $this->recordNames([$set])[self::recordKey($set)] ?? null;
    }

    /**
     * The names of the plans and roles some sets name, in one statement for each type of record.
     *
     * @param  list<PeopleSetChoice>  $sets  The sets.
     * @return array<string, string> The name, by {@see recordKey()}; a set that names nothing on record is left out.
     */
    public function recordNames(array $sets): array
    {
        $ids = [PeopleSetKey::OnPlan->value => [], PeopleSetKey::RoleHolders->value => []];
        foreach ($sets as $set) {
            if ($set->recordId !== null && isset($ids[$set->key->value])) {
                $ids[$set->key->value][$set->recordId] = true;
            }
        }
        $names = [];
        foreach ($ids as $key => $wanted) {
            if ($wanted === []) {
                continue;
            }
            $query = $key === PeopleSetKey::OnPlan->value ? Plan::query() : Role::query();
            foreach ($query->whereIn('public_id', array_map(strval(...), array_keys($wanted)))->get(['public_id', 'name']) as $record) {
                $names[$key.':'.$record->public_id] = (string) $record->name;
            }
        }

        return $names;
    }

    /**
     * How {@see recordNames()} names the record of a set.
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    public static function recordKey(PeopleSetChoice $set): string
    {
        return $set->key->value.':'.($set->recordId ?? '');
    }

    /**
     * Who a set is, in words a person reads: "members", "members on the plan Monthly".
     *
     * @param  PeopleSetChoice  $set  The set.
     */
    public function peopleWords(PeopleSetChoice $set): string
    {
        $name = $this->recordName($set);

        return match ($set->key) {
            PeopleSetKey::OnPlan => $name === null ? $set->key->words() : 'members on the plan '.$name,
            PeopleSetKey::RoleHolders => $name === null ? $set->key->words() : 'the holders of the role '.$name,
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace => $set->key->words(),
        };
    }

    /**
     * Make a channel automatic, inside the caller's transaction: one the transport lists, which its own
     * account joins, or one it makes.
     *
     * @param  AutomaticChannelWriting  $writing  What is asked for.
     * @return AutomaticChannel|Refusal A refusal with code `unknownReference` naming `pluginId` for a
     *                                  transport that is not an installed chat transport, or `peopleSet` for
     *                                  a set that cannot be chosen; `chatTransportWindingDown` for one that
     *                                  is not in use; `noWorkingChannel` for one that does not keep its
     *                                  channels' members, a channel it does not list, or one it may not
     *                                  join; `channelAlreadyAutomatic` for a channel that is automatic
     *                                  already; `channelNameTaken` for a name a channel there has;
     *                                  `unavailable` when it cannot be asked now.
     */
    public function create(AutomaticChannelWriting $writing): AutomaticChannel|Refusal
    {
        $plugin = $this->registry->find($writing->pluginId);
        if ($plugin === null || $plugin->recordId === null || $plugin->manifest->capability !== Capability::MessageTransportInterface) {
            return self::unknownReference('pluginId', 'No chat plugin has that id.');
        }
        if (! PluginWork::New->allowedIn($plugin->state)) {
            return new Refusal(RefusalCode::ChatTransportWindingDown, "The {$plugin->name()} plugin is being wound down, or is off, and takes no new automatic channel.", 'A plugin that is not in use takes on nothing new (INT-15), and an automatic channel is new work.');
        }
        if (! $this->sets->choosable($writing->peopleSet)) {
            return self::unknownReference('peopleSet', 'That set of people, or the plan or role it names, is not on record.');
        }
        $transport = $this->registry->messageTransport($plugin);
        if ($transport instanceof Refusal) {
            return self::unavailable($plugin);
        }
        if (! $transport->keepsPlaceMembers()) {
            return new Refusal(RefusalCode::NoWorkingChannel, "The {$plugin->name()} plugin does not add or remove people in channels.", 'The plugin does not declare keepsPlaceMembers (SLK-1).');
        }
        if (! $this->locks->takeForTransaction('channels.automaticAt.'.$plugin->recordId, self::LOCK_WAIT_SECONDS)) {
            return self::unavailable($plugin);
        }
        if ($writing->place !== null && $this->isAutomatic($plugin->recordId, $writing->place)) {
            return self::alreadyAutomatic();
        }
        $place = $writing->place === null ? $this->make($plugin, $transport, (string) $writing->name, $writing->private) : $this->join($plugin, $transport, $writing->place);
        if ($place instanceof Refusal) {
            return $place;
        }
        if ($this->isAutomatic($plugin->recordId, $place->place)) {
            return self::alreadyAutomatic();
        }
        $channel = new AutomaticChannel;
        $channel->plugin_id = $plugin->recordId;
        $channel->place = $place->place;
        $channel->name = $place->name;
        $channel->private = $place->private;
        $channel->people_set = $writing->peopleSet->key;
        $channel->people_set_record = $writing->peopleSet->recordId;
        $channel->save();

        return $channel;
    }

    /**
     * Delete an automatic channel, inside the caller's transaction: the channel and everyone in it stay,
     * and nobody is added or removed any more.
     *
     * @param  AutomaticChannel  $channel  The channel.
     */
    public function delete(AutomaticChannel $channel): void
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
     * Whether a channel at a transport is automatic already.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  string  $place  The channel's id there.
     */
    private function isAutomatic(int $pluginRecordId, string $place): bool
    {
        return AutomaticChannel::query()->where('plugin_id', $pluginRecordId)->where('place', $place)->exists();
    }

    /**
     * The refusal of a channel that is automatic already.
     */
    private static function alreadyAutomatic(): Refusal
    {
        return new Refusal(RefusalCode::ChannelAlreadyAutomatic, 'That channel already adds and removes people by itself. Delete that automatic channel first to have it follow other people.', 'An automatic channel exists for this channel at the plugin.', ['place' => 'Automatic already.']);
    }

    /**
     * Find a channel the transport lists and have its own account join it.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  GuardedMessageTransportPlugin  $transport  It, guarded.
     * @param  string  $placeId  The channel's id there.
     */
    private function join(InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, string $placeId): MessagePlace|Refusal
    {
        $found = null;
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_PLACE_PAGES && $found === null; $pages++) {
            $page = $transport->listPlaces($cursor);
            if ($page instanceof Refusal) {
                return self::unavailable($plugin);
            }
            foreach ($page->places as $place) {
                if ($place->place === $placeId) {
                    $found = $place;
                }
            }
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        if ($found === null) {
            return new Refusal(RefusalCode::NoWorkingChannel, "The {$plugin->name()} plugin does not keep that channel. Choose one of the channels it lists.", 'The place is not among those the plugin lists as able to be kept.', ['place' => 'Not a channel the plugin keeps.']);
        }
        $joined = $transport->joinPlace($found->place);
        if ($joined instanceof Refusal) {
            return self::unavailable($plugin);
        }
        if ($joined === PlaceMemberChange::NotAllowed) {
            return new Refusal(RefusalCode::NoWorkingChannel, "The {$plugin->name()} app may not join that channel. Add the app to the channel in {$plugin->name()}, then try again.", 'The plugin answered that its own account may not join the place.', ['place' => 'The app may not join it.']);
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
    private function make(InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, string $name, bool $private): MessagePlace|Refusal
    {
        $made = $transport->createPlace($name, $private);

        return match (true) {
            $made instanceof MessagePlace => $made,
            $made === PlaceNotCreated::NameTaken => new Refusal(RefusalCode::ChannelNameTaken, "A channel in {$plugin->name()} already has that name. Choose that channel, or another name.", 'The plugin answered that a place has the name.', ['name' => 'Taken.']),
            $made === PlaceNotCreated::NotAllowed => new Refusal(RefusalCode::NoWorkingChannel, "{$plugin->name()} did not allow a channel to be made with that name. Try another name, or make the channel there and choose it.", 'The plugin answered that the name is not taken or a place may not be made.', ['name' => 'Not allowed.']),
            default => self::unavailable($plugin),
        };
    }
}
