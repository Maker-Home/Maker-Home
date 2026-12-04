<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * Who a message to a person is from, as the record that caused it keeps it (docs/design.md MSG-8): the person
 * or the integration key that wrote it, by row key; the words shown as its sender where it names nobody, as an
 * admin's message sent as the organization's general sender does; and the registration whose thread it is of.
 */
final readonly class MessageWriter
{
    /**
     * @param  ?int  $personKey  The row key of the person who wrote it under their own name; null for none.
     * @param  ?int  $integrationKeyKey  The row key of the integration key that wrote it; null for none.
     * @param  ?string  $sender  The words shown as its sender where it names nobody; null otherwise.
     * @param  ?string  $eventRegistrationId  The public id of the registration whose thread it is of; null for none.
     */
    public function __construct(
        public ?int $personKey,
        public ?int $integrationKeyKey,
        public ?string $sender,
        public ?string $eventRegistrationId,
    ) {}

    /**
     * A message sent under words that name nobody.
     *
     * @param  string  $sender  The words shown as its sender.
     */
    public static function sender(string $sender): self
    {
        return new self(null, null, $sender, null);
    }
}
