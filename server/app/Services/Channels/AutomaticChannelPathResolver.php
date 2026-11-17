<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Contracts\PathRecordResolver;
use App\Models\Channels\AutomaticChannel;

/**
 * Resolves `automaticChannelId` in a path (docs/design.md SEC-10, SLK-4): an automatic channel by its
 * public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class AutomaticChannelPathResolver implements PathRecordResolver
{
    /**
     * @param  AutomaticChannels  $channels  The channels.
     */
    public function __construct(private AutomaticChannels $channels) {}

    /**
     * The channel an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AutomaticChannel
    {
        return $this->channels->find($value);
    }
}
