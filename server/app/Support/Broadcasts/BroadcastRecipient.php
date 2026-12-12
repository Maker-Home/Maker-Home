<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;

/**
 * One recipient of a send on one channel, as it was worked out when the send started (docs/design.md
 * MSG-4): an email address in lower case, a number in its international form, or a destination at its
 * transport, written as the transport's row key, a colon and the destination's name, so one name at two
 * transports is two destinations; the person on record it is for, where one is; and for a destination, the
 * transport.
 */
final readonly class BroadcastRecipient
{
    /**
     * @param  BroadcastChannel  $channel  The channel.
     * @param  string  $destination  The address, the number or the destination, as {@see self::where()} reads it.
     * @param  ?int  $personKey  The row key of the person it is for; null for an address a subscription gave, and for a destination.
     * @param  ?int  $pluginRecordId  The row key of the transport a destination is at; null for any other.
     */
    public function __construct(
        public BroadcastChannel $channel,
        public string $destination,
        public ?int $personKey,
        public ?int $pluginRecordId,
    ) {}

    /**
     * A recipient that is a destination at a transport.
     *
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  string  $destination  The transport's own name for the destination.
     */
    public static function destination(int $pluginRecordId, string $destination): self
    {
        return new self(BroadcastChannel::ChatChannel, $pluginRecordId.':'.$destination, null, $pluginRecordId);
    }

    /**
     * Where a message goes: the address or the number as it is, and for a destination its name alone.
     */
    public function where(): string
    {
        if ($this->channel !== BroadcastChannel::ChatChannel) {
            return $this->destination;
        }
        $colon = strpos($this->destination, ':');

        return $colon === false ? $this->destination : substr($this->destination, $colon + 1);
    }
}
