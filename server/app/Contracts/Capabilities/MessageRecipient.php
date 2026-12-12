<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Who a message goes to (docs/design.md section 14.1): one person, by their address on the channel, or a
 * destination, a mailing list or a chat channel, by its id at the outside system. Exactly one is given.
 * Nothing personal goes to a destination (codingStandards Answers, failures and guards).
 */
final readonly class MessageRecipient
{
    /**
     * @param  ?string  $address  A person's address on the channel.
     * @param  ?string  $destination  A destination's id at the outside system.
     *
     * @throws PluginNonsense When not exactly one is given, or it is empty.
     */
    private function __construct(
        public ?string $address,
        public ?string $destination,
    ) {
        if (($address === null) === ($destination === null) || trim((string) ($address ?? $destination)) === '') {
            throw new PluginNonsense('A message goes to one person or one destination.');
        }
    }

    /**
     * One person.
     *
     * @param  string  $address  Their address on the channel.
     */
    public static function person(string $address): self
    {
        return new self($address, null);
    }

    /**
     * A destination.
     *
     * @param  string  $destination  Its id at the outside system.
     */
    public static function destination(string $destination): self
    {
        return new self(null, $destination);
    }

    /**
     * Whether it is a destination.
     */
    public function isDestination(): bool
    {
        return $this->destination !== null;
    }
}
