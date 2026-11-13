<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * Where one message on one channel goes (docs/design.md MSG-1): a person's address on the channel, or a
 * shared place, and for a chat channel the transport the account or the place is at.
 */
final readonly class Destination
{
    /**
     * @param  ?string  $address  A person's email address or chat account; null for a shared place.
     * @param  ?string  $place  A shared place's name at its transport; null for a person.
     * @param  ?int  $providerRecordId  The row key of the transport it is at, for a chat channel; null for
     *                                  email, which any transport that carries email takes. Never leaves the server.
     */
    public function __construct(
        public ?string $address,
        public ?string $place,
        public ?int $providerRecordId,
    ) {}

    /**
     * The address or the place, as the do-not-send list and the record hold it.
     */
    public function where(): string
    {
        return (string) ($this->address ?? $this->place);
    }
}
