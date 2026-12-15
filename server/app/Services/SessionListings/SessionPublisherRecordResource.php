<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\SessionListings\ListSessionPublishers;
use App\Http\Resources\SessionListings\SessionPublisher;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Integrations\InstalledPlugin;

/**
 * A destination a session can be posted to, with its defaults, as {@see ListSessionPublishers} gives its row to the caller,
 * built again under the lock a change of its defaults takes, for the check of that change's `If-Match`
 * (docs/design.md API-26, EVT-38): the plugin's row locked `FOR UPDATE` ({@see SessionPublisherDefaultRepository::set()}).
 * It has no read of one, so its tag is its row's. A caller without the list's permission drew no version, and is
 * asked no tag, and a plugin that is no destination a session can be posted to now is given to nobody.
 */
final readonly class SessionPublisherRecordResource implements PathRecordResource
{
    /** The path parameter that names a destination. */
    public const string PARAMETER = 'publisherId';

    /**
     * @param  SessionListingDestinations  $destinations  The destinations a session can be posted to now.
     * @param  SessionPublisherDefaultRepository  $defaults  The destinations' defaults.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares.
     */
    public function __construct(
        private SessionListingDestinations $destinations,
        private SessionPublisherDefaultRepository $defaults,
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
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?SessionPublisher
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof InstalledPlugin || $named->recordId === null || ! $this->reads->isGranted($caller, ListSessionPublishers::class)) {
            return null;
        }
        PluginRecord::query()->whereKey($named->recordId)->lockForUpdate()->first();
        foreach ($this->destinations->all() as $destination) {
            if ($destination->id()->value === $named->id->value) {
                return SessionPublisher::of($destination, $this->defaults->ofPlace($destination));
            }
        }

        return null;
    }
}
