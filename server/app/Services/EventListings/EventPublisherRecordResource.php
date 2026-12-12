<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\EventListings\ListEventPublishers;
use App\Http\Resources\EventListings\EventPublisher;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Integrations\InstalledPlugin;

/**
 * A destination an event can be posted to, with its defaults, as {@see ListEventPublishers} gives its row to the caller,
 * built again under the lock a change of its defaults takes, for the check of that change's `If-Match`
 * (docs/design.md API-26, EVT-38): the plugin's row locked `FOR UPDATE` ({@see EventPublisherDefaultRepository::set()}).
 * It has no read of one, so its tag is its row's. A caller without the list's permission drew no version, and is
 * asked no tag, and a plugin that is no destination an event can be posted to now is given to nobody.
 */
final readonly class EventPublisherRecordResource implements PathRecordResource
{
    /** The path parameter that names a destination. */
    public const string PARAMETER = 'publisherId';

    /**
     * @param  EventListingDestinations  $destinations  The destinations an event can be posted to now.
     * @param  EventPublisherDefaultRepository  $defaults  The destinations' defaults.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares.
     */
    public function __construct(
        private EventListingDestinations $destinations,
        private EventPublisherDefaultRepository $defaults,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the plugin's row, and answer the destination's row as the list would; nothing where the list gives the
     * caller none, or the plugin is no destination now.
     *
     * @param  ResolvedPath  $path  The path's records, the plugin among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?EventPublisher
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof InstalledPlugin || $named->recordId === null || ! $this->reads->isGranted($caller, ListEventPublishers::class)) {
            return null;
        }
        PluginRecord::query()->whereKey($named->recordId)->lockForUpdate()->first();
        foreach ($this->destinations->all() as $destination) {
            if ($destination->id()->value === $named->id->value) {
                return EventPublisher::of($destination, $this->defaults->ofPlace($destination));
            }
        }

        return null;
    }
}
