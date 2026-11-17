<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Http\Resources\Channels\AutomaticChannel;
use App\Http\Resources\Channels\AutomaticChannelPeopleSet;
use App\Http\Resources\Channels\ChannelPeopleSetRecord;
use App\Models\Channels\AutomaticChannel as AutomaticChannelRecord;
use App\Models\Integrations\PluginRecord;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PublicId;

/**
 * The answers of automatic channels (docs/design.md SLK-4): each channel with the set it follows, its
 * plan or role named, and how its last run went, read for a whole page in a fixed number of statements.
 */
final readonly class ChannelAnswers
{
    /**
     * @param  AutomaticChannels  $channels  The plan or role a set names.
     * @param  ChannelSyncMarks  $syncs  How each last run went.
     */
    public function __construct(
        private AutomaticChannels $channels,
        private ChannelSyncMarks $syncs,
    ) {}

    /**
     * The answer of one channel.
     *
     * @param  AutomaticChannelRecord  $channel  The channel.
     */
    public function one(AutomaticChannelRecord $channel): AutomaticChannel
    {
        return $this->many([$channel])[0];
    }

    /**
     * The answers of some channels, in their order.
     *
     * @param  list<AutomaticChannelRecord>  $channels  The channels.
     * @return list<AutomaticChannel>
     *
     * @throws \LogicException When a channel's chat transport has no record, which its reference forbids.
     */
    public function many(array $channels): array
    {
        $keys = array_map(static fn (AutomaticChannelRecord $channel): int => $channel->id, $channels);
        $syncs = $this->syncs->of($keys);
        $pluginIds = [];
        $pluginKeys = array_values(array_unique(array_map(static fn (AutomaticChannelRecord $channel): int => $channel->plugin_id, $channels)));
        if ($pluginKeys !== []) {
            foreach (PluginRecord::query()->whereIn('id', $pluginKeys)->get(['id', 'public_id']) as $plugin) {
                $pluginIds[$plugin->id] = $plugin->publicId();
            }
        }

        $names = $this->channels->recordNames(array_map(static fn (AutomaticChannelRecord $channel): PeopleSetChoice => $channel->peopleSet(), $channels));

        return array_map(static function (AutomaticChannelRecord $channel) use ($syncs, $pluginIds, $names): AutomaticChannel {
            $set = $channel->peopleSet();
            $name = $names[AutomaticChannels::recordKey($set)] ?? null;
            $sync = $syncs[$channel->id] ?? null;

            return new AutomaticChannel(
                $channel->publicId(),
                $pluginIds[$channel->plugin_id] ?? throw new \LogicException('An automatic channel is at a plugin on record.'),
                $channel->place,
                $channel->name,
                $channel->private,
                new AutomaticChannelPeopleSet(
                    $set->key,
                    $name === null || $set->recordId === null ? null : new ChannelPeopleSetRecord(self::id($set->recordId), $name),
                ),
                ! $set->key->onlyGrows(),
                $sync?->syncedAt,
                $sync?->problem?->sentence(),
                $channel->created_at,
            );
        }, $channels);
    }

    /**
     * A plan's or role's public id as kept on the channel.
     *
     * @param  string  $recordId  The id.
     *
     * @throws \LogicException When it is not one, which choosing the set forbids.
     */
    private static function id(string $recordId): PublicId
    {
        $id = PublicId::fromText($recordId);

        return $id instanceof PublicId ? $id : throw new \LogicException('A set names a plan or role by its public id.');
    }
}
