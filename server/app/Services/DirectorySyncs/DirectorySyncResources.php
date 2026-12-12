<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Http\Resources\DirectorySyncs\DirectorySyncPeopleSet;
use App\Http\Resources\PeopleSets\PeopleSetRecord;
use App\Http\Resources\Reference;
use App\Models\DirectorySyncs\DirectorySync as DirectorySyncRecord;
use App\Models\Integrations\PluginRecord;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;

/**
 * The answers of directory syncs (docs/design.md SLK-4): each channel with the set it follows, its
 * record named, and how its last run went, read for a whole page in a fixed number of statements.
 */
final readonly class DirectorySyncResources
{
    /**
     * @param  PeopleSets  $sets  The record each set names, and whether it only grows.
     * @param  DirectorySyncMarks  $syncs  How each last run went.
     */
    public function __construct(
        private PeopleSets $sets,
        private DirectorySyncMarks $syncs,
    ) {}

    /**
     * The answer of one channel.
     *
     * @param  DirectorySyncRecord  $channel  The channel.
     */
    public function one(DirectorySyncRecord $channel): DirectorySync
    {
        return $this->many([$channel])[0];
    }

    /**
     * The answers of some channels, in their order.
     *
     * @param  list<DirectorySyncRecord>  $channels  The channels.
     * @return list<DirectorySync>
     *
     * @throws \LogicException When a channel's chat transport has no record, which its reference forbids.
     */
    public function many(array $channels): array
    {
        $keys = array_map(static fn (DirectorySyncRecord $channel): int => $channel->id, $channels);
        $syncs = $this->syncs->of($keys);
        $plugins = [];
        $pluginKeys = array_values(array_unique(array_map(static fn (DirectorySyncRecord $channel): int => $channel->plugin_id, $channels)));
        if ($pluginKeys !== []) {
            foreach (PluginRecord::query()->whereIn('id', $pluginKeys)->get(['id', 'public_id', 'name']) as $plugin) {
                $plugins[$plugin->id] = $plugin;
            }
        }

        $choices = array_map(static fn (DirectorySyncRecord $channel): PeopleSetChoice => $channel->peopleSet(), $channels);
        $names = $this->sets->recordNames($choices);
        $growing = $this->sets->onlyGrowing($choices);

        return array_map(static function (DirectorySyncRecord $channel) use ($syncs, $plugins, $names, $growing): DirectorySync {
            $set = $channel->peopleSet();
            $sync = $syncs[$channel->id] ?? null;
            $plugin = $plugins[$channel->plugin_id] ?? throw new \LogicException('A directory sync is at a plugin on record.');

            return new DirectorySync(
                $channel->publicId(),
                Reference::byId($plugin->publicId(), $plugin->name),
                $channel->channel_reference,
                $channel->channel_name,
                $channel->channel_private,
                new DirectorySyncPeopleSet(
                    $set->key,
                    PeopleSetRecord::of($set, $names),
                ),
                ! ($growing[PeopleSets::recordKey($set)] ?? $set->key->isGrowOnly()),
                $sync?->syncedAt,
                $sync?->problem?->sentence($plugin->name),
                $channel->created_at,
            );
        }, $channels);
    }
}
