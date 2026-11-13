<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Who a message goes to (docs/design.md section 14.1): one person, by their address on the channel, or a
 * shared place, a mailing list or a channel, by its name at the outside system. Exactly one is given.
 * Nothing personal goes to a shared place (codingStandards Answers, failures and guards).
 */
final readonly class MessageRecipient
{
    /**
     * @param  ?string  $address  A person's address on the channel.
     * @param  ?string  $place  A shared place's name at the outside system.
     *
     * @throws ProviderNonsense When not exactly one is given, or it is empty.
     */
    private function __construct(
        public ?string $address,
        public ?string $place,
    ) {
        if (($address === null) === ($place === null) || trim((string) ($address ?? $place)) === '') {
            throw new ProviderNonsense('A message goes to one person or one shared place.');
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
     * A shared place.
     *
     * @param  string  $place  Its name at the outside system.
     */
    public static function place(string $place): self
    {
        return new self(null, $place);
    }

    /**
     * Whether it is a shared place.
     */
    public function isPlace(): bool
    {
        return $this->place !== null;
    }
}
