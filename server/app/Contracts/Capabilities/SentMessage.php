<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a transport answers for a message it took (docs/design.md MSG-8).
 */
final readonly class SentMessage
{
    /**
     * @param  string  $outsideMessageId  The outside system's own id for it, which a delivery report names.
     * @param  \DateTimeImmutable  $sentAt  When the outside system took it.
     *
     * @throws PluginNonsense When the id is empty.
     */
    public function __construct(
        public string $outsideMessageId,
        public \DateTimeImmutable $sentAt,
    ) {
        if (trim($outsideMessageId) === '') {
            throw new PluginNonsense('A sent message has the outside system\'s id.');
        }
    }
}
