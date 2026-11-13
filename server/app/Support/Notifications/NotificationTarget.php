<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * One recipient of a notification with the values its wording is filled with (docs/design.md NTF-1,
 * MSG-8, R42): the plain parameters, which the message's record keeps, and the secret ones, such as a
 * link that carries a secret, which go into the message the transport carries and nowhere else: never
 * the record, the log or the audit trail (LOG-3, SEC-32).
 */
final readonly class NotificationTarget
{
    /**
     * @param  Recipient  $recipient  Who it goes to.
     * @param  array<string, string>  $parameters  The plain parameters, by name.
     * @param  array<string, string>  $secrets  The secret parameters, by name.
     */
    public function __construct(
        public Recipient $recipient,
        public array $parameters,
        #[\SensitiveParameter] public array $secrets = [],
    ) {}

    /**
     * Every value the wording is filled with.
     *
     * @return array<string, string>
     */
    public function values(): array
    {
        return [...$this->parameters, ...$this->secrets];
    }
}
