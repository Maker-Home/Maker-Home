<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * Where one message on one channel goes (docs/design.md MSG-1, SEC-14): a person's address on the
 * channel, or a destination, and for a chat channel the transport the account or the destination is at; and
 * whether the address is one known to be the person's. An email address is known when it was confirmed
 * or is one they sign in with; a chat account and a destination are always known, since nobody types
 * them in. An address not known has a cap of its own (R80).
 */
final readonly class Destination
{
    /**
     * @param  ?string  $address  A person's email address or chat account; null for a destination.
     * @param  ?string  $destination  A destination's name at its transport; null for a person.
     * @param  ?int  $pluginRecordId  The row key of the transport it is at, for a chat channel; null for
     *                                email, which any transport that carries email takes. Never leaves the server.
     * @param  bool  $confirmed  Whether the address is known to be the person's.
     */
    public function __construct(
        public ?string $address,
        public ?string $destination,
        public ?int $pluginRecordId,
        public bool $confirmed = true,
    ) {}

    /**
     * The address or the destination, as the do-not-send list and the record hold it.
     */
    public function where(): string
    {
        return (string) ($this->address ?? $this->destination);
    }
}
