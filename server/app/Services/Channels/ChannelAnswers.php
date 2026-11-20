<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Http\Resources\Channels\AutomaticChannel;
use App\Http\Resources\Channels\AutomaticChannelPeopleSet;
use App\Http\Resources\PeopleSets\PeopleSetRecord;
use App\Models\Channels\AutomaticChannel as AutomaticChannelRecord;
use App\Models\Integrations\PluginRecord;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;

/**
 * The answers of automatic channels (docs/design.md SLK-4): each channel with the set it follows, its
 * record named, and how its last run went, read for a whole page in a fixed number of statements.
 */
final readonly class ChannelAnswers
{
    /**
     * @param  PeopleSets  $sets  The record each set names, and whether it only grows.
     * @param  ChannelSyncMarks  $syncs  How each last run went.
     */
    public function __construct(
        private PeopleSets $sets,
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

        $choices = array_map(static fn (AutomaticChannelRecord $channel): PeopleSetChoice => $channel->peopleSet(), $channels);
        $names = $this->sets->recordNames($choices);
        $growing = $this->sets->onlyGrowing($choices);

        return array_map(static function (AutomaticChannelRecord $channel) use ($syncs, $pluginIds, $names, $growing): AutomaticChannel {
            $set = $channel->peopleSet();
            $sync = $syncs[$channel->id] ?? null;

            return new AutomaticChannel(
                $channel->publicId(),
                $pluginIds[$channel->plugin_id] ?? throw new \LogicException('An automatic channel is at a plugin on record.'),
                $channel->place,
                $channel->name,
                $channel->private,
                new AutomaticChannelPeopleSet(
                    $set->key,
                    PeopleSetRecord::of($set, $names),
                ),
                ! ($growing[PeopleSets::recordKey($set)] ?? $set->key->onlyGrows()),
                $sync?->syncedAt,
                $sync?->problem?->sentence(),
                $channel->created_at,
            );
        }, $channels);
    }
}
